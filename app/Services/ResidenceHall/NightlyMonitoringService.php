<?php

namespace App\Services\ResidenceHall;

use App\Models\FacultyLoading\SchoolYear;
use App\Models\ResidenceHall\RhClinicReferral;
use App\Models\ResidenceHall\RhClinicReferrer;
use App\Models\ResidenceHall\RhIntern;
use App\Models\ResidenceHall\RhLeavePass;
use App\Models\ResidenceHall\RhNightlyEvent;
use App\Models\ResidenceHall\RhNightlyHeadcountLine;
use App\Models\ResidenceHall\RhNightlyRecord;
use App\Models\ResidenceHall\RhNightlyReview;
use App\Models\User;
use App\Services\DigitalSignatureService;
use App\Services\Discipline\StudentResolver;
use App\Services\NotificationService;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * SWR-2026-0016 — Dorm Nightly Monitoring: 6 PM Headcount, 7 PM Study Time, 10 PM Lights Off.
 * The SSD Chief confirms each hall's night the next morning (one rh_nightly_reviews row per night and hall).
 *
 * The "night" is the evening the duty started. Forms open at 5:00 PM and a night can still be filed until
 * 12 NN the next day (flagged late); between 12 NN and 5:00 PM nothing can be filed.
 */
class NightlyMonitoringService
{
    public const HALLS = ['BRH', 'GRH'];

    public const FORMS = [
        RhNightlyRecord::HEADCOUNT  => ['label' => 'Headcount',  'time' => '18:00'],
        RhNightlyRecord::STUDY_TIME => ['label' => 'Study Time', 'time' => '19:00'],
        RhNightlyRecord::LIGHTS_OFF => ['label' => 'Lights Off', 'time' => '22:00'],
    ];

    public const OPENS_AT_HOUR      = 17;
    public const CLOSES_AT_HOUR     = 12;   // next day
    public const LATE_AFTER_MINUTES = 120;
    public const MAX_PHOTOS         = 3;
    public const MAX_PHOTO_BYTES    = 5 * 1024 * 1024;

    private const PHOTO_MIMES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

    private const ACCESS = ['rh.nightly.submit', 'rh.nightly.view', 'rh.nightly.correct', 'rh.nightly.review', 'rh.nightly.export'];

    public function __construct(
        private StudentResolver $students,
        private DigitalSignatureService $signatures,
    ) {}

    // ── Access ───────────────────────────────────────────────────────────────

    /** Halls the user may see: their own `rh_hall`, or both when it is not set. */
    public function halls(User $user): array
    {
        if (! $user->isSuperAdmin() && ! $user->hasAnyPermission(self::ACCESS)) {
            return [];
        }

        return $user->rh_hall ? [$user->rh_hall] : self::HALLS;
    }

    public function canAccessHall(User $user, string $hall): bool
    {
        return in_array($hall, $this->halls($user), true);
    }

    public function canEdit(User $user, RhNightlyRecord $record): bool
    {
        if ($record->review?->isConfirmed() || ! $this->canAccessHall($user, $record->residence_hall)) {
            return false;
        }

        return $user->isSuperAdmin()
            || $user->hasPermission('rh.nightly.correct')
            || ($record->submitted_by === $user->id && $user->hasPermission('rh.nightly.submit'));
    }

    /** Anyone who works the hall may add a note to a night that is already locked. */
    public function canAddend(User $user, string $hall): bool
    {
        return $this->canAccessHall($user, $hall)
            && ($user->isSuperAdmin() || $user->hasAnyPermission(['rh.nightly.submit', 'rh.nightly.correct', 'rh.nightly.review']));
    }

    /** Active users who hold $permission through a role. Excludes the Administrator bypass (see ClinicReferralService). */
    private function holdersOf(string $permission)
    {
        return User::where('status', '<>', 'inactive')->whereHas(
            'roles',
            fn ($r) => $r->where('name', '<>', 'Administrator')
                ->whereHas('permissions', fn ($p) => $p->where('name', $permission))
        );
    }

    // ── Night / time rules ───────────────────────────────────────────────────

    /** Which night a submission made at $at belongs to, or null while forms are closed (12 NN to 5 PM). */
    public function nightFor(Carbon $at): ?string
    {
        if ($at->hour >= self::OPENS_AT_HOUR) {
            return $at->toDateString();
        }

        return $at->hour < self::CLOSES_AT_HOUR ? $at->copy()->subDay()->toDateString() : null;
    }

    /** The night a viewer should land on: tonight once it has started, otherwise last night. */
    public function defaultNight(?Carbon $now = null): string
    {
        $now ??= now();

        return $now->hour >= self::OPENS_AT_HOUR ? $now->toDateString() : $now->copy()->subDay()->toDateString();
    }

    public function scheduledAt(string $night, string $type): Carbon
    {
        return Carbon::parse($night . ' ' . self::FORMS[$type]['time'], config('app.timezone'));
    }

    // ── Roster ───────────────────────────────────────────────────────────────

    /**
     * Every active dormer of the hall (current school year), ordered by grade then name, with the leave
     * pass they were out on at headcount time, if any.
     *
     * @return array<int, array{intern_id:int, student_id:int, name:string, grade:?int, room:?string, leave:?array}>
     */
    public function roster(string $hall, string $night): array
    {
        $syId = SchoolYear::where('is_current', true)->value('id');

        $rows = DB::table('rh_interns as i')
            ->join('students as s', 's.id', '=', 'i.student_id')
            ->join('rh_rooms as r', 'r.id', '=', 'i.rh_room_id')
            ->where('i.status', 'active')
            ->where('r.residence_hall', $hall)
            ->when($syId, fn ($q) => $q->where('i.school_year_id', $syId))
            ->get(['i.id as intern_id', 's.id as student_id', 's.lastname', 's.firstname', 's.middlename', 'r.room_number']);

        if ($rows->isEmpty()) {
            return [];
        }

        $grades = $this->gradeLevels($rows->pluck('student_id')->all(), $syId);
        $leaves = $this->leavesAt($rows->pluck('intern_id')->all(), $this->headcountMoment($night));

        return $rows->map(fn ($r) => [
            'intern_id'  => (int) $r->intern_id,
            'student_id' => (int) $r->student_id,
            'name'       => $this->students->formatName($r),
            'grade'      => $grades[$r->student_id] ?? null,
            'room'       => $r->room_number,
            'leave'      => $leaves[$r->intern_id] ?? null,
        ])->sortBy([
            fn ($a, $b) => ($a['grade'] ?? 99) <=> ($b['grade'] ?? 99),
            fn ($a, $b) => strcasecmp($a['name'], $b['name']),
        ])->values()->all();
    }

    /** @return array<int,int> student_id => grade level */
    private function gradeLevels(array $studentIds, ?int $syId): array
    {
        $map = [];

        if ($syId) {
            DB::table('student_enrollments')
                ->where('school_year_id', $syId)->whereIn('student_id', $studentIds)
                ->whereIn('status', ['enrolled', 'on_leave'])->orderBy('id')
                ->get(['student_id', 'grade_level'])
                ->each(function ($e) use (&$map) {
                    if (! empty($e->grade_level)) {
                        $map[$e->student_id] = (int) $e->grade_level;
                    }
                });
        }

        $missing = array_values(array_diff($studentIds, array_keys($map)));
        if ($missing) {
            // Same legacy fallback as StudentSectionResolver: newest section_students row.
            DB::table('section_students')->whereIn('studentid', $missing)->orderBy('id')
                ->get(['studentid', 'levelid'])
                ->each(function ($e) use (&$map) {
                    if (! empty($e->levelid)) {
                        $map[$e->studentid] = (int) $e->levelid;
                    }
                });
        }

        return $map;
    }

    /** The moment the 6 PM count is taken: the scheduled time, or now while the form is being filled in earlier. */
    private function headcountMoment(string $night): Carbon
    {
        $scheduled = $this->scheduledAt($night, RhNightlyRecord::HEADCOUNT);

        return now()->lt($scheduled) ? now() : $scheduled;
    }

    /** @return array<int, array{id:int, text:string}> intern_id => leave pass the dormer was out on at $at */
    private function leavesAt(array $internIds, Carbon $at): array
    {
        $out = [];

        RhLeavePass::whereIn('rh_intern_id', $internIds)
            ->whereIn('status', ['departed', 'overdue', 'returned'])
            ->whereNotNull('actual_departure_at')
            ->where('actual_departure_at', '<=', $at)
            ->where(fn ($q) => $q->whereNull('actual_return_at')->orWhere('actual_return_at', '>', $at))
            ->orderBy('id')
            ->get(['id', 'rh_intern_id', 'purpose', 'destination'])
            ->each(function ($p) use (&$out) {
                $why = Str::headline((string) $p->purpose);
                $out[$p->rh_intern_id] = [
                    'id'   => $p->id,
                    'text' => 'On approved leave pass #' . $p->id . ' (' . $why . ($p->destination ? ', ' . $p->destination : '') . ')',
                ];
            });

        return $out;
    }

    /** Clinic referrals of this hall filed tonight that the user is allowed to see (no health text). */
    public function clinicReferrals(User $user, string $hall, string $night): array
    {
        $start = Carbon::parse($night . ' 17:00', config('app.timezone'));

        return RhClinicReferral::visibleTo($user)
            ->where('residence_hall', $hall)
            ->whereBetween('referred_at', [$start, $start->copy()->addHours(19)])
            ->orderBy('referred_at')
            ->get(['id', 'reference_no', 'student_name', 'grade_section', 'referred_at', 'status'])
            ->map(fn ($r) => [
                'id'            => $r->id,
                'reference_no'  => $r->reference_no,
                'student_name'  => $r->student_name,
                'grade_section' => $r->grade_section,
                'time'          => $r->referred_at->format('g:i A'),
                'status'        => $r->status,
                'url'           => route('rh.clinic-referrals.show', $r->id),
            ])->all();
    }

    /** Names offered under "Checked / Monitored by" (the same list as the clinic referral form). */
    public function checkers(?string $hall)
    {
        return RhClinicReferrer::where('is_active', true)
            ->when($hall, fn ($q) => $q->where(fn ($w) => $w->whereNull('residence_hall')->orWhere('residence_hall', $hall)))
            ->orderByRaw("FIELD(role_label, 'Dorm Manager', 'Dorm Staff', 'Dorm Volunteer')")
            ->orderBy('name')
            ->get(['id', 'name', 'role_label']);
    }

    // ── Submit ───────────────────────────────────────────────────────────────

    /**
     * @param array{hall:?string, checked_by_type:string, referrer_id:?int, remarks:?string, photos:array,
     *              lines:array<int, array{rh_intern_id:int, present:?bool, remarks:?string, leave_pass_id:?int}>} $data
     */
    public function submit(User $actor, string $type, array $data): RhNightlyRecord
    {
        $this->assertType($type);

        $now   = now();
        $night = $this->nightFor($now);
        if (! $night) {
            throw ValidationException::withMessages(['form' => 'Nightly forms open at 5:00 PM.']);
        }

        $hall = $this->resolveHall($actor, $data['hall'] ?? null);
        [$byUserId, $referrerId, $byName] = $this->resolveChecker($actor, $data);

        $photos = array_values(array_filter($data['photos'] ?? [], 'is_string'));
        if (count($photos) < 1) {
            throw ValidationException::withMessages(['photos' => 'Attach at least one photo as proof.']);
        }
        if (count($photos) > self::MAX_PHOTOS) {
            throw ValidationException::withMessages(['photos' => 'Up to ' . self::MAX_PHOTOS . ' photos per form.']);
        }

        $lines    = $type === RhNightlyRecord::HEADCOUNT ? $this->validatedLines($hall, $night, $data['lines'] ?? []) : [];
        $uploaded = [];

        try {
            $record = DB::transaction(function () use ($actor, $type, $night, $hall, $now, $data, $byUserId, $referrerId, $byName, $photos, $lines, &$uploaded) {
                $review = RhNightlyReview::firstOrCreate(['night_date' => $night, 'residence_hall' => $hall]);
                $review = RhNightlyReview::lockForUpdate()->find($review->id);

                if ($review->isConfirmed()) {
                    throw ValidationException::withMessages(['form' => 'The SSD Chief has already confirmed this night.']);
                }
                if (RhNightlyRecord::where('rh_nightly_review_id', $review->id)->where('form_type', $type)->exists()) {
                    throw ValidationException::withMessages(['form' => self::FORMS[$type]['label'] . ' has already been submitted for this night. Open it to correct it.']);
                }

                $late = $now->gt($this->scheduledAt($night, $type)->addMinutes(self::LATE_AFTER_MINUTES));

                $record = RhNightlyRecord::create([
                    'rh_nightly_review_id' => $review->id,
                    'night_date'           => $night,
                    'residence_hall'       => $hall,
                    'form_type'            => $type,
                    'submitted_at'         => $now,
                    'is_late'              => $late,
                    'remarks'              => filled($data['remarks'] ?? null) ? trim($data['remarks']) : null,
                    'referrer_id'          => $referrerId,
                    'checked_by_user_id'   => $byUserId,
                    'checked_by_name'      => $byName,
                    'submitted_by'         => $actor->id,
                    'present_count'        => $lines ? count(array_filter($lines, fn ($l) => $l['is_present'])) : null,
                    'absent_count'         => $lines ? count(array_filter($lines, fn ($l) => ! $l['is_present'])) : null,
                ]);

                $keys = [];
                foreach ($photos as $i => $dataUri) {
                    $keys[] = $uploaded[] = $this->storePhoto($record->id, $dataUri, "photos.{$i}");
                }
                $record->update(['photo_keys' => $keys]);

                foreach ($lines as $line) {
                    RhNightlyHeadcountLine::create($line + ['rh_nightly_record_id' => $record->id]);
                }

                $this->log($review->id, $record->id, $actor, 'submitted', self::FORMS[$type]['label'] . ($late ? ' (late)' : ''));

                return $record;
            });
        } catch (QueryException $e) {
            $this->discard($uploaded);
            if (($e->errorInfo[0] ?? null) === '23000') { // two people pressed Submit at once
                throw ValidationException::withMessages(['form' => self::FORMS[$type]['label'] . ' has just been submitted by someone else. Open it to correct it.']);
            }
            throw $e;
        } catch (\Throwable $e) {
            $this->discard($uploaded);
            throw $e;
        }

        return $record;
    }

    public function update(User $actor, int $id, array $data): RhNightlyRecord
    {
        $new      = array_values(array_filter($data['photos'] ?? [], 'is_string'));
        $uploaded = [];
        $dropped  = [];

        try {
            $record = DB::transaction(function () use ($actor, $id, $data, $new, &$uploaded, &$dropped) {
                $record = RhNightlyRecord::lockForUpdate()->findOrFail($id);
                $review = RhNightlyReview::lockForUpdate()->findOrFail($record->rh_nightly_review_id);
                $record->setRelation('review', $review);

                if (! $this->canAccessHall($actor, $record->residence_hall)) {
                    abort(404);
                }
                if (! $this->canEdit($actor, $record)) {
                    throw ValidationException::withMessages(['form' => $review->isConfirmed()
                        ? 'The SSD Chief has confirmed this night. Add an addendum instead.'
                        : 'You cannot edit this record.']);
                }

                $changed = [];
                $remarks = filled($data['remarks'] ?? null) ? trim($data['remarks']) : null;

                // 'keep' = a manager correcting someone else's record without changing who checked it.
                if (($data['checked_by_type'] ?? 'self') !== 'keep') {
                    [$byUserId, $referrerId, $byName] = $this->resolveChecker($actor, $data);
                    $record->fill(['checked_by_user_id' => $byUserId, 'referrer_id' => $referrerId, 'checked_by_name' => $byName]);
                }
                $record->fill(['remarks' => $remarks]);
                if ($record->isDirty('checked_by_name')) {
                    $changed[] = 'checked by';
                }
                if ($record->isDirty('remarks')) {
                    $changed[] = 'remarks';
                }

                // Photos: keep the chosen existing ones, add the new ones, 1..3 in total.
                $old  = $record->photo_keys ?? [];
                $keep = collect($data['keep_photos'] ?? [])->map(fn ($i) => (int) $i)->unique()
                    ->filter(fn ($i) => isset($old[$i]))->map(fn ($i) => $old[$i])->values()->all();
                if (count($keep) + count($new) < 1) {
                    throw ValidationException::withMessages(['photos' => 'Attach at least one photo as proof.']);
                }
                if (count($keep) + count($new) > self::MAX_PHOTOS) {
                    throw ValidationException::withMessages(['photos' => 'Up to ' . self::MAX_PHOTOS . ' photos per form.']);
                }
                foreach ($new as $i => $dataUri) {
                    $keep[] = $uploaded[] = $this->storePhoto($record->id, $dataUri, "photos.{$i}");
                }
                $dropped = array_values(array_diff($old, $keep));
                if ($dropped || $uploaded) {
                    $changed[] = 'photos';
                }
                $record->photo_keys = $keep;

                if ($record->form_type === RhNightlyRecord::HEADCOUNT) {
                    $this->updateLines($record, $data['lines'] ?? [], $changed);
                }

                if ($changed || $record->isDirty()) {
                    $record->save();
                    // Field names only: absence reasons can be health related.
                    $this->log($review->id, $record->id, $actor, 'edited', 'Changed: ' . implode(', ', $changed ?: ['details']));
                }

                return $record;
            });
        } catch (\Throwable $e) {
            $this->discard($uploaded);
            throw $e;
        }

        $this->discard($dropped);

        return $record;
    }

    private function updateLines(RhNightlyRecord $record, array $input, array &$changed): void
    {
        $in    = collect($input)->keyBy(fn ($l) => (int) ($l['rh_intern_id'] ?? 0));
        $lines = $record->lines()->get();
        $flips = 0;

        foreach ($lines as $line) {
            $row = $in->get($line->rh_intern_id);
            $present = $row['present'] ?? null;
            if ($present === null) {
                throw ValidationException::withMessages(['lines' => 'Every dormer must be marked Present or Absent.']);
            }
            $present = filter_var($present, FILTER_VALIDATE_BOOLEAN);
            $reason  = trim((string) ($row['remarks'] ?? ''));
            if (! $present && $reason === '') {
                throw ValidationException::withMessages(["lines.{$line->rh_intern_id}.remarks" => 'Enter the reason for the absence.']);
            }

            $line->fill([
                'is_present'    => $present,
                'remarks'       => $present ? null : $reason,
                'leave_pass_id' => $present ? null : $line->leave_pass_id,
            ]);
            if ($line->isDirty()) {
                $line->save();
                $flips++;
            }
        }

        if ($flips) {
            $changed[] = "{$flips} headcount " . Str::plural('mark', $flips);
        }
        $record->present_count = $lines->where('is_present', true)->count();
        $record->absent_count  = $lines->where('is_present', false)->count();
    }

    /** @return array<int, array> rows ready for rh_nightly_headcount_lines */
    private function validatedLines(string $hall, string $night, array $input): array
    {
        $roster = collect($this->roster($hall, $night));
        if ($roster->isEmpty()) {
            throw ValidationException::withMessages(['lines' => 'There are no active dormers in this hall.']);
        }

        $in = collect($input)->keyBy(fn ($l) => (int) ($l['rh_intern_id'] ?? 0));

        $unmarked = $roster->filter(fn ($d) => ! $in->has($d['intern_id']) || ($in[$d['intern_id']]['present'] ?? null) === null);
        if ($unmarked->isNotEmpty()) {
            throw ValidationException::withMessages(['lines' => 'Mark every dormer Present or Absent. Not marked: '
                . $unmarked->take(3)->pluck('name')->implode('; ') . ($unmarked->count() > 3 ? ' and ' . ($unmarked->count() - 3) . ' more' : '') . '.']);
        }

        $out = [];
        foreach ($roster as $d) {
            $row     = $in[$d['intern_id']];
            $present = filter_var($row['present'], FILTER_VALIDATE_BOOLEAN);
            $reason  = trim((string) ($row['remarks'] ?? ''));
            if (! $present && $reason === '') {
                throw ValidationException::withMessages(["lines.{$d['intern_id']}.remarks" => 'Enter the reason for the absence.']);
            }

            $out[] = [
                'rh_intern_id'  => $d['intern_id'],
                'student_id'    => $d['student_id'],
                'student_name'  => $d['name'],
                'grade_section' => $d['grade'] ? 'Grade ' . $d['grade'] : null,
                'room_number'   => $d['room'],
                'is_present'    => $present,
                'remarks'       => $present ? null : $reason,
                // Only keep the link when the client's suggestion is the pass we found ourselves.
                'leave_pass_id' => ! $present && $d['leave'] && (int) ($row['leave_pass_id'] ?? 0) === $d['leave']['id'] ? $d['leave']['id'] : null,
            ];
        }

        return $out;
    }

    private function assertType(string $type): void
    {
        abort_unless(isset(self::FORMS[$type]), 404);
    }

    private function resolveHall(User $actor, ?string $requested): string
    {
        $hall = $actor->rh_hall ?: $requested;
        if (! $hall || ! $this->canAccessHall($actor, $hall)) {
            throw ValidationException::withMessages(['hall' => 'Choose the residence hall.']);
        }

        return $hall;
    }

    /** @return array{0: ?int, 1: ?int, 2: string} user id, referrer id, display name */
    private function resolveChecker(User $actor, array $data): array
    {
        if (($data['checked_by_type'] ?? 'self') === 'self') {
            return [$actor->id, null, $actor->name];
        }

        $referrer = RhClinicReferrer::where('is_active', true)->find($data['referrer_id'] ?? 0);
        if (! $referrer) {
            throw ValidationException::withMessages(['referrer_id' => 'Choose a name from the Checked / Monitored by list.']);
        }

        return [$referrer->user_id, $referrer->id, $referrer->name];
    }

    // ── Photos ───────────────────────────────────────────────────────────────

    private function storePhoto(int $recordId, string $dataUri, string $field): string
    {
        if (! preg_match('#^data:image/(?:jpeg|png|webp);base64,#i', $dataUri)) {
            throw ValidationException::withMessages([$field => 'Photos must be JPG, PNG or WEBP images.']);
        }

        $binary = base64_decode(substr($dataUri, strpos($dataUri, ',') + 1), true);
        if ($binary === false || $binary === '' || strlen($binary) > self::MAX_PHOTO_BYTES) {
            throw ValidationException::withMessages([$field => 'Each photo must be a valid image of 5 MB or less.']);
        }

        // Trust the bytes, not the declared type.
        $info = @getimagesizefromstring($binary);
        $ext  = $info ? (self::PHOTO_MIMES[$info['mime']] ?? null) : null;
        if (! $ext) {
            throw ValidationException::withMessages([$field => 'Photos must be JPG, PNG or WEBP images.']);
        }

        // No makeDirectory(): an S3 key with slashes is enough.
        $key = "rh/nightly/{$recordId}/" . Str::uuid() . ".{$ext}";
        Storage::disk('s3')->put($key, $binary, ['ContentType' => $info['mime']]);

        return $key;
    }

    private function discard(array $keys): void
    {
        foreach ($keys as $key) {
            try {
                Storage::disk('s3')->delete($key);
            } catch (\Throwable) {
                // A leftover private object is harmless; never mask the real error.
            }
        }
    }

    // ── SSD Chief review ─────────────────────────────────────────────────────

    public function confirm(User $actor, string $night, string $hall, ?string $remarks, ?string $pin): RhNightlyReview
    {
        $this->signatures->assertSigningPin($actor, $pin);

        return DB::transaction(function () use ($actor, $night, $hall, $remarks) {
            if (! $actor->hasPermission('rh.nightly.review') && ! $actor->isSuperAdmin()) {
                throw ValidationException::withMessages(['status' => 'You cannot confirm nightly records.']);
            }
            if (! $this->canAccessHall($actor, $hall)) {
                abort(404);
            }
            if (now()->lte(Carbon::parse($night, config('app.timezone'))->addDay()->startOfDay())) {
                throw ValidationException::withMessages(['status' => 'The night is not over yet. Confirm it tomorrow morning.']);
            }

            $review = RhNightlyReview::firstOrCreate(['night_date' => $night, 'residence_hall' => $hall]);
            $review = RhNightlyReview::lockForUpdate()->find($review->id);

            if ($review->isConfirmed()) {
                throw ValidationException::withMessages(['status' => 'This night has already been confirmed.']);
            }
            if ($review->records()->where('submitted_by', $actor->id)->exists()) {
                throw ValidationException::withMessages(['status' => 'You filed one of these forms, so someone else must confirm the night.']);
            }

            $review->update([
                'status'                 => RhNightlyReview::CONFIRMED,
                'confirmed_by'           => $actor->id,
                'confirmed_at'           => now(),
                'review_remarks'         => filled($remarks) ? trim($remarks) : null,
                'confirmed_pin_verified' => ! empty($actor->signature_pin),
            ]);
            $this->log($review->id, null, $actor, 'confirmed');

            return $review;
        });
    }

    public function addAddendum(User $actor, string $night, string $hall, string $note): void
    {
        $review = RhNightlyReview::where('night_date', $night)->where('residence_hall', $hall)->first();

        if (! $review || ! $this->canAddend($actor, $hall)) {
            throw ValidationException::withMessages(['note' => 'You cannot add to this night.']);
        }

        $this->log($review->id, null, $actor, 'addendum', trim($note));
    }

    // ── Audit ────────────────────────────────────────────────────────────────

    public function log(int $reviewId, ?int $recordId, ?User $user, string $action, ?string $note = null): void
    {
        RhNightlyEvent::create([
            'rh_nightly_review_id' => $reviewId,
            'rh_nightly_record_id' => $recordId,
            'user_id'              => $user?->id,
            'action'               => $action,
            'note'                 => $note,
            'ip_address'           => request()?->ip(),
        ]);
    }

    /** Record a page view, at most once per user per night every 10 minutes. */
    public function logView(RhNightlyReview $review, User $user): void
    {
        $recent = RhNightlyEvent::where('rh_nightly_review_id', $review->id)
            ->where('user_id', $user->id)->where('action', 'viewed')
            ->where('created_at', '>=', now()->subMinutes(10))->exists();

        if (! $recent) {
            $this->log($review->id, null, $user, 'viewed');
        }
    }

    // ── Board / summaries ────────────────────────────────────────────────────

    /**
     * What happened in one hall on one night.
     *
     * @return array{forms:int, missing:array<int,string>, late:int, absent:?int}
     */
    public function summarize(?RhNightlyReview $review): array
    {
        $records = $review ? $review->records()->get() : collect();
        $done    = $records->pluck('form_type')->all();

        return [
            'forms'   => count($done),
            'missing' => collect(self::FORMS)->reject(fn ($f, $t) => in_array($t, $done, true))->pluck('label')->values()->all(),
            'late'    => $records->where('is_late', true)->count(),
            'absent'  => $records->firstWhere('form_type', RhNightlyRecord::HEADCOUNT)?->absent_count,
        ];
    }

    /** The one-line digest used in the 8:00 AM notice. */
    private function digest(string $hall, array $s): string
    {
        $line = "{$hall} {$s['forms']}/3 forms";
        if ($s['absent'] !== null) {
            $line .= ", {$s['absent']} absent";
        }
        if ($s['missing'] && $s['forms'] > 0) {
            $line .= ' (no ' . implode(', ', $s['missing']) . ')';
        } elseif ($s['forms'] === 0) {
            $line = "{$hall} no forms submitted";
        }

        return $line;
    }

    /**
     * 8:00 AM: tell each SSD Chief how the night before went. Counts only, so nothing about a dormer
     * leaves the page. Idempotent per night and hall through rh_nightly_reviews.notified_at.
     *
     * @return array{night:string, notified:int, halls:int}
     */
    public function sendMorningSummary(?string $night = null): array
    {
        $night ??= now()->subDay()->toDateString();

        $reviews = collect();
        foreach (self::HALLS as $hall) {
            $active = DB::table('rh_interns as i')->join('rh_rooms as r', 'r.id', '=', 'i.rh_room_id')
                ->where('i.status', 'active')->where('r.residence_hall', $hall)->exists();
            $review = RhNightlyReview::where('night_date', $night)->where('residence_hall', $hall)->first();

            // A hall with dormers but no forms at all still needs the Chief's eyes.
            if (! $review && $active) {
                $review = RhNightlyReview::create(['night_date' => $night, 'residence_hall' => $hall]);
            }
            if ($review && ! $review->notified_at) {
                $reviews->put($hall, $review);
            }
        }

        if ($reviews->isEmpty()) {
            return ['night' => $night, 'notified' => 0, 'halls' => 0];
        }

        $label     = Carbon::parse($night)->format('M j');
        $url       = route('rh.nightly.index', ['date' => $night]);
        $digest    = $reviews->map(fn ($r, $hall) => $this->digest($hall, $this->summarize($r)));
        $notified  = 0;

        foreach ($this->holdersOf('rh.nightly.review')->get() as $chief) {
            $halls = $chief->rh_hall ? array_intersect([$chief->rh_hall], $reviews->keys()->all()) : $reviews->keys()->all();
            if (! $halls) {
                continue;
            }
            NotificationService::notifyUser(
                $chief, 'Dorm Nightly Monitoring', 'Night of ' . $label,
                collect($halls)->map(fn ($h) => $digest[$h])->implode(' · '), $url,
            );
            $notified++;
        }

        if ($notified > 0) {
            foreach ($reviews as $review) {
                $review->forceFill(['notified_at' => now()])->save();
                $this->log($review->id, null, null, 'notified', 'Morning notice to the SSD Chief');
            }
        }

        return ['night' => $night, 'notified' => $notified, 'halls' => $reviews->count()];
    }

    /** Pending-confirmation nights that have already ended, limited to the user's halls. */
    public function pendingReviewCount(User $user): int
    {
        return RhNightlyReview::whereIn('residence_hall', $this->halls($user))
            ->where('status', RhNightlyReview::PENDING)
            ->where('night_date', '<', now()->toDateString())
            ->count();
    }
}

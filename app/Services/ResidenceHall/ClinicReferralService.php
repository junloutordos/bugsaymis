<?php

namespace App\Services\ResidenceHall;

use App\Models\FacultyLoading\SchoolYear;
use App\Models\ResidenceHall\RhClinicReferral;
use App\Models\ResidenceHall\RhClinicReferralEvent;
use App\Models\ResidenceHall\RhClinicReferrer;
use App\Models\ResidenceHall\RhIntern;
use App\Models\User;
use App\Services\Discipline\StudentResolver;
use App\Services\DigitalSignatureService;
use App\Services\NotificationService;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * SWR-2026-0017 — Dormers Clinic Referral workflow: Pending → Acknowledged (Clinic Nurse) → Concurred (SSD Chief).
 *
 * Health information: notifications never carry complaint text, every state change and every
 * detail view is written to rh_clinic_referral_events, and records are never hard-deleted.
 */
class ClinicReferralService
{
    public const MAX_PHOTOS         = 3;
    public const MAX_PHOTO_BYTES    = 5 * 1024 * 1024;
    public const BACKDATE_LIMIT_DAYS = 14;

    private const PHOTO_MIMES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

    public function __construct(
        private StudentResolver $students,
        private DigitalSignatureService $signatures,
    ) {}

    // ── Lookups ──────────────────────────────────────────────────────────────

    /**
     * Active users who hold $permission through one of their roles. Unlike User::havingPermission() this
     * does not count the Administrator bypass, so administrators are not offered as nurses or pinged
     * with every health referral.
     */
    private function holdersOf(string $permission)
    {
        return User::where('status', '<>', 'inactive')->whereHas(
            'roles',
            fn ($r) => $r->where('name', '<>', 'Administrator')
                ->whereHas('permissions', fn ($p) => $p->where('name', $permission))
        );
    }

    /** Clinic Nurses = active users who hold the acknowledge permission. */
    public function nurses(): Collection
    {
        return $this->holdersOf('rh.clinic-referrals.acknowledge')->orderBy('name')->get(['id', 'name']);
    }

    public function referrers(?string $hall): Collection
    {
        return RhClinicReferrer::where('is_active', true)
            ->when($hall, fn ($q) => $q->where(fn ($w) => $w->whereNull('residence_hall')->orWhere('residence_hall', $hall)))
            ->orderByRaw("FIELD(role_label, 'Dorm Manager', 'Dorm Staff', 'Dorm Volunteer')")
            ->orderBy('name')
            ->get(['id', 'name', 'role_label', 'residence_hall']);
    }

    /** Active dormers of the current school year, limited to the user's hall. */
    public function searchDormers(User $user, string $term, int $limit = 20): array
    {
        $term = trim($term);
        $hall = $user->rh_hall ?: null;
        $syId = SchoolYear::where('is_current', true)->value('id');

        $rows = DB::table('rh_interns as i')
            ->join('students as s', 's.id', '=', 'i.student_id')
            ->leftJoin('rh_rooms as r', 'r.id', '=', 'i.rh_room_id')
            ->where('i.status', 'active')
            ->when($syId, fn ($q) => $q->where('i.school_year_id', $syId))
            ->when($hall, fn ($q) => $q->where('r.residence_hall', $hall))
            ->when($term !== '', function ($q) use ($term) {
                $q->where(function ($w) use ($term) {
                    $w->where('s.lastname', 'like', "%{$term}%")
                      ->orWhere('s.firstname', 'like', "%{$term}%")
                      ->orWhereRaw("CONCAT(s.lastname, ', ', s.firstname) LIKE ?", ["%{$term}%"]);
                });
            })
            ->orderBy('s.lastname')->orderBy('s.firstname')
            ->limit(max(1, min($limit, 30)))
            ->get(['i.id as intern_id', 's.id', 's.lastname', 's.firstname', 's.middlename',
                   'r.residence_hall', 'r.room_number']);

        return $rows->map(fn ($s) => [
            'intern_id'     => $s->intern_id,
            'name'          => $this->students->formatName($s),
            'grade_section' => $this->students->resolveGradeSection($s) ?: null,
            'hall'          => $s->residence_hall,
            'room'          => $s->room_number,
        ])->all();
    }

    // ── Form 1: submit ───────────────────────────────────────────────────────

    /**
     * @param array{referred_at: Carbon, referred_by_type: string, referrer_id: ?int, referred_to_user_id: int,
     *              entries: array<int, array{rh_intern_id: int, complaints: string, intervention: string, remarks: ?string, photos: array}>} $data
     * @return Collection<int, RhClinicReferral>
     */
    public function submit(User $actor, array $data): Collection
    {
        $hall = $actor->rh_hall ?: null;

        $nurse = $this->nurses()->firstWhere('id', (int) $data['referred_to_user_id']);
        if (! $nurse) {
            throw ValidationException::withMessages(['referred_to_user_id' => 'Choose an active Clinic Nurse.']);
        }

        [$byUserId, $referrerId, $byName] = $this->resolveReferrer($actor, $data);

        $batch    = (string) Str::uuid();
        $uploaded = [];
        $created  = collect();

        try {
            DB::transaction(function () use ($actor, $data, $hall, $batch, $nurse, $byUserId, $referrerId, $byName, &$uploaded, &$created) {
                foreach ($data['entries'] as $i => $entry) {
                    $intern = RhIntern::with('room')->where('status', 'active')->find($entry['rh_intern_id']);
                    $roomHall = $intern?->room?->residence_hall;
                    if (! $intern || ($hall && $roomHall !== $hall)) {
                        throw ValidationException::withMessages(["entries.{$i}.rh_intern_id" => 'Choose a dormer from the list.']);
                    }

                    $student = $this->students->resolve($intern->student_id);

                    $ref = RhClinicReferral::create([
                        'batch_uuid'          => $batch,
                        'rh_intern_id'        => $intern->id,
                        'student_id'          => $intern->student_id,
                        'student_name'        => $student['name'] ?? ('Student #' . $intern->student_id),
                        'grade_section'       => $student['grade_section'] ?: null,
                        'residence_hall'      => $roomHall,
                        'referred_at'         => $data['referred_at'],
                        'complaints'          => trim($entry['complaints']),
                        'intervention'        => trim($entry['intervention']),
                        'remarks'             => filled($entry['remarks'] ?? null) ? trim($entry['remarks']) : null,
                        'referred_by_user_id' => $byUserId,
                        'referrer_id'         => $referrerId,
                        'referred_by_name'    => $byName,
                        'referred_to_user_id' => $nurse->id,
                        'submitted_by'        => $actor->id,
                        'status'              => RhClinicReferral::PENDING,
                    ]);

                    $ref->reference_no = sprintf('RCR-%s-%05d', now()->format('Y'), $ref->id);

                    $keys = [];
                    foreach (array_slice($entry['photos'] ?? [], 0, self::MAX_PHOTOS) as $j => $dataUri) {
                        $keys[] = $uploaded[] = $this->storePhoto($ref->id, $dataUri, "entries.{$i}.photos.{$j}");
                    }
                    $ref->photo_keys = $keys ?: null;
                    $ref->save();

                    $this->log($ref, $actor, 'submitted', null, RhClinicReferral::PENDING);
                    $created->push($ref);
                }
            });
        } catch (\Throwable $e) {
            foreach ($uploaded as $key) {
                Storage::disk('s3')->delete($key);
            }
            throw $e;
        }

        return $created;
    }

    /** @return array{0: ?int, 1: ?int, 2: string} user id, referrer id, display name */
    private function resolveReferrer(User $actor, array $data): array
    {
        if (($data['referred_by_type'] ?? 'self') === 'self') {
            return [$actor->id, null, $actor->name];
        }

        $referrer = RhClinicReferrer::where('is_active', true)->find($data['referrer_id'] ?? 0);
        if (! $referrer) {
            throw ValidationException::withMessages(['referrer_id' => 'Choose a name from the Referred by list.']);
        }

        return [$referrer->user_id, $referrer->id, $referrer->name];
    }

    private function storePhoto(int $referralId, string $dataUri, string $field): string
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
        $key = "rh/clinic-referrals/{$referralId}/" . Str::uuid() . ".{$ext}";
        Storage::disk('s3')->put($key, $binary, ['ContentType' => $info['mime']]);

        return $key;
    }

    // ── Pending-state edits ──────────────────────────────────────────────────

    public function canEdit(User $user, RhClinicReferral $ref): bool
    {
        if (! $ref->isPending()) {
            return false;
        }

        return $ref->submitted_by === $user->id
            || ($user->hasPermission('rh.clinic-referrals.view-all') && $this->inUserHall($user, $ref))
            || $user->isSuperAdmin();
    }

    /** Anyone who may edit — or filed it — may attach an addendum, which is the only change allowed once locked. */
    public function canAddend(User $user, RhClinicReferral $ref): bool
    {
        return $ref->submitted_by === $user->id
            || ($user->hasPermission('rh.clinic-referrals.view-all') && $this->inUserHall($user, $ref))
            || $user->isSuperAdmin();
    }

    public function update(User $actor, int $id, array $data): RhClinicReferral
    {
        return DB::transaction(function () use ($actor, $id, $data) {
            $ref = RhClinicReferral::visibleTo($actor)->lockForUpdate()->findOrFail($id);

            if (! $this->canEdit($actor, $ref)) {
                throw ValidationException::withMessages([
                    'status' => $ref->isPending()
                        ? 'You cannot edit this referral.'
                        : 'This referral is locked. Add an addendum instead.',
                ]);
            }

            if (! $this->nurses()->contains('id', (int) $data['referred_to_user_id'])) {
                throw ValidationException::withMessages(['referred_to_user_id' => 'Choose an active Clinic Nurse.']);
            }

            $ref->fill([
                'referred_at'         => $data['referred_at'],
                'complaints'          => trim($data['complaints']),
                'intervention'        => trim($data['intervention']),
                'remarks'             => filled($data['remarks'] ?? null) ? trim($data['remarks']) : null,
                'referred_to_user_id' => (int) $data['referred_to_user_id'],
            ]);

            $changed = array_keys($ref->getDirty());
            if (! $changed) {
                return $ref;
            }

            // A different nurse starts the notification cycle again.
            if ($ref->isDirty('referred_to_user_id')) {
                $ref->nurse_notified_at = null;
                $ref->reminder_count    = 0;
                $ref->escalated_at      = null;
            }

            $ref->save();
            // Field names only — never the health text itself.
            $this->log($ref, $actor, 'edited', $ref->status, $ref->status, 'Changed: ' . implode(', ', $changed));

            return $ref;
        });
    }

    public function addAddendum(User $actor, int $id, string $note): RhClinicReferral
    {
        $ref = RhClinicReferral::visibleTo($actor)->findOrFail($id);

        if (! $this->canAddend($actor, $ref)) {
            throw ValidationException::withMessages(['note' => 'You cannot add to this referral.']);
        }

        $this->log($ref, $actor, 'addendum', $ref->status, $ref->status, trim($note));

        return $ref;
    }

    // ── Form 2: Clinic Nurse acknowledgment ──────────────────────────────────

    public function acknowledge(User $actor, int $id, ?string $remarks, ?string $pin): RhClinicReferral
    {
        $this->signatures->assertSigningPin($actor, $pin);

        $ref = DB::transaction(function () use ($actor, $id, $remarks) {
            $ref = RhClinicReferral::visibleTo($actor)->lockForUpdate()->findOrFail($id);

            if (! $actor->hasPermission('rh.clinic-referrals.acknowledge') || $ref->referred_to_user_id !== $actor->id) {
                throw ValidationException::withMessages(['status' => 'Only the Clinic Nurse this referral is addressed to can acknowledge it.']);
            }
            if ($ref->submitted_by === $actor->id) {
                throw ValidationException::withMessages(['status' => 'You cannot acknowledge a referral you filed.']);
            }
            if (! $ref->isPending()) {
                throw ValidationException::withMessages(['status' => 'This referral has already been acknowledged.']);
            }

            $ref->update([
                'status'                    => RhClinicReferral::ACKNOWLEDGED,
                'acknowledged_by'           => $actor->id,
                'acknowledged_at'           => now(),
                'acknowledgment_remarks'    => filled($remarks) ? trim($remarks) : null,
                'acknowledged_pin_verified' => ! empty($actor->signature_pin),
            ]);
            $this->log($ref, $actor, 'acknowledged', RhClinicReferral::PENDING, RhClinicReferral::ACKNOWLEDGED);

            return $ref;
        });

        $this->notifyAcknowledged($ref, $actor);

        return $ref;
    }

    // ── Form 3: SSD Chief concurrence ────────────────────────────────────────

    public function concur(User $actor, int $id, ?string $remarks, ?string $pin): RhClinicReferral
    {
        $this->signatures->assertSigningPin($actor, $pin);

        $ref = DB::transaction(function () use ($actor, $id, $remarks) {
            $ref = RhClinicReferral::visibleTo($actor)->lockForUpdate()->findOrFail($id);

            if (! $actor->hasPermission('rh.clinic-referrals.concur')) {
                throw ValidationException::withMessages(['status' => 'You cannot concur with this referral.']);
            }
            if (in_array($actor->id, [$ref->submitted_by, $ref->acknowledged_by], true)) {
                throw ValidationException::withMessages(['status' => 'You cannot concur with a referral you filed or acknowledged.']);
            }
            if ($ref->status !== RhClinicReferral::ACKNOWLEDGED) {
                throw ValidationException::withMessages(['status' => 'Only acknowledged referrals can be concurred.']);
            }

            $ref->update([
                'status'                 => RhClinicReferral::CONCURRED,
                'concurred_by'           => $actor->id,
                'concurred_at'           => now(),
                'concurrence_remarks'    => filled($remarks) ? trim($remarks) : null,
                'concurred_pin_verified' => ! empty($actor->signature_pin),
            ]);
            $this->log($ref, $actor, 'concurred', RhClinicReferral::ACKNOWLEDGED, RhClinicReferral::CONCURRED);

            return $ref;
        });

        if ($ref->submitted_by !== $actor->id && ($submitter = User::find($ref->submitted_by))) {
            NotificationService::notifyUser(
                $submitter, 'Clinic Referral', $ref->reference_no, 'Concurred by the SSD Chief',
                route('rh.clinic-referrals.show', $ref->id),
            );
        }

        return $ref;
    }

    // ── Audit ────────────────────────────────────────────────────────────────

    public function log(RhClinicReferral $ref, ?User $user, string $action, ?string $from = null, ?string $to = null, ?string $note = null): void
    {
        RhClinicReferralEvent::create([
            'rh_clinic_referral_id' => $ref->id,
            'user_id'               => $user?->id,
            'action'                => $action,
            'from_status'           => $from,
            'to_status'             => $to,
            'note'                  => $note,
            'ip_address'            => request()?->ip(),
        ]);
    }

    /** Record a detail view, at most once per user per referral every 10 minutes. */
    public function logView(RhClinicReferral $ref, User $user): void
    {
        $recent = RhClinicReferralEvent::where('rh_clinic_referral_id', $ref->id)
            ->where('user_id', $user->id)->where('action', 'viewed')
            ->where('created_at', '>=', now()->subMinutes(10))->exists();

        if (! $recent) {
            $this->log($ref, $user, 'viewed');
        }
    }

    // ── Notifications (never include complaints / symptoms) ──────────────────

    private function notifyAcknowledged(RhClinicReferral $ref, User $nurse): void
    {
        if ($ref->submitted_by !== $nurse->id && ($submitter = User::find($ref->submitted_by))) {
            NotificationService::notifyUser(
                $submitter, 'Clinic Referral', $ref->reference_no, 'Acknowledged by the Clinic Nurse',
                route('rh.clinic-referrals.show', $ref->id),
            );
        }

        $chiefs = $this->holdersOf('rh.clinic-referrals.concur')->where('id', '<>', $nurse->id)->get();
        foreach ($chiefs as $chief) {
            if ($chief->rh_hall && $chief->rh_hall !== $ref->residence_hall) {
                continue;
            }
            NotificationService::notifyUser(
                $chief, 'Clinic Referral', $ref->reference_no, 'Awaiting your concurrence',
                route('rh.clinic-referrals.show', $ref->id),
            );
        }
    }

    /**
     * 8:00 AM job. (1) First notice to each nurse about pending referrals from the night before,
     * (2) a reminder the next morning, (3) escalation to the Dormitory Manager on the third morning.
     *
     * @return array{notified: int, reminded: int, escalated: int}
     */
    public function sendDueNotices(?Carbon $now = null): array
    {
        $now ??= now();
        $url   = route('rh.clinic-referrals.index', ['status' => 'pending']);
        $count = ['notified' => 0, 'reminded' => 0, 'escalated' => 0];

        $firstNotice = RhClinicReferral::where('status', RhClinicReferral::PENDING)
            ->whereNull('nurse_notified_at')->where('created_at', '<=', $now)->get();
        $count['notified'] = $this->notifyNurses($firstNotice, 'Clinic Referral', 'Pending your acknowledgment', $url, $now, 'First notice', countsAs: 'notify');

        // 20 h / 44 h instead of 24 h / 48 h so a late scheduler tick never skips a morning.
        $reminder = RhClinicReferral::where('status', RhClinicReferral::PENDING)
            ->where('reminder_count', 0)->whereNotNull('nurse_notified_at')
            ->where('nurse_notified_at', '<=', $now->copy()->subHours(20))->get();
        $count['reminded'] = $this->notifyNurses($reminder, 'Clinic Referral Reminder', 'Still pending your acknowledgment', $url, $now, 'Reminder', countsAs: 'remind');

        $escalate = RhClinicReferral::where('status', RhClinicReferral::PENDING)
            ->where('reminder_count', '>=', 1)->whereNull('escalated_at')
            ->where('nurse_notified_at', '<=', $now->copy()->subHours(44))->get();
        $count['escalated'] = $this->escalate($escalate, $now);

        return $count;
    }

    private function notifyNurses(Collection $refs, string $type, string $status, string $url, Carbon $now, string $note, string $countsAs): int
    {
        $sent = 0;
        foreach ($refs->groupBy('referred_to_user_id') as $nurseId => $group) {
            $nurse = User::where('status', '<>', 'inactive')->find($nurseId);
            if ($nurse) {
                $n = $group->count();
                NotificationService::notifyUser($nurse, $type, $n . ' clinic ' . Str::plural('referral', $n), $status, $url);
                $sent += $n;
            }

            foreach ($group as $ref) {
                $ref->forceFill($countsAs === 'notify'
                    ? ['nurse_notified_at' => $now]
                    : ['reminder_count' => $ref->reminder_count + 1])->save();
                $this->log($ref, null, 'reminded', RhClinicReferral::PENDING, RhClinicReferral::PENDING, $note);
            }
        }

        return $sent;
    }

    private function escalate(Collection $refs, Carbon $now): int
    {
        $managers = $this->holdersOf('rh.clinic-referrals.view-all')->get();
        $url      = route('rh.clinic-referrals.index', ['status' => 'pending']);

        foreach ($refs->groupBy('residence_hall') as $hall => $group) {
            $n = $group->count();
            foreach ($managers as $manager) {
                if ($manager->rh_hall && $manager->rh_hall !== $hall) {
                    continue;
                }
                NotificationService::notifyUser(
                    $manager, 'Clinic Referral', $n . ' clinic ' . Str::plural('referral', $n),
                    'Not yet acknowledged by the Clinic Nurse', $url,
                );
            }
            foreach ($group as $ref) {
                $ref->forceFill(['escalated_at' => $now])->save();
                $this->log($ref, null, 'escalated', RhClinicReferral::PENDING, RhClinicReferral::PENDING, 'Escalated to the Dormitory Manager');
            }
        }

        return $refs->count();
    }

    private function inUserHall(User $user, RhClinicReferral $ref): bool
    {
        return ! $user->rh_hall || $user->rh_hall === $ref->residence_hall;
    }
}

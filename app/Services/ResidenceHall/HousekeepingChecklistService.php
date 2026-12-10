<?php

namespace App\Services\ResidenceHall;

use App\Mail\RhHousekeepingBatchMail;
use App\Models\ResidenceHall\RhClinicReferrer;
use App\Models\ResidenceHall\RhHousekeepingBatch;
use App\Models\ResidenceHall\RhHousekeepingCheck;
use App\Models\ResidenceHall\RhRoom;
use App\Models\User;
use App\Services\Approvals\ApprovalDecisionNotifier;
use App\Services\DigitalSignatureService;
use App\Services\NotificationService;
use App\Support\NotifyMail;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * SWR-2026-0057 — Online Good Housekeeping Checklist (PSHS-00-F-RHU-05).
 *
 * The Dorm Assistant scores every room of a hall for the day (items 1–12, 4 = Very Good … 1 = Needs
 * Improvement), names the Dorm In-Charge who inspected, and submits the batch with their signing PIN.
 * The SSD Chief reviews the whole batch: conform it (PIN), or return named rooms with remarks, which
 * reopen only those rooms for correction and resubmission.
 */
class HousekeepingChecklistService
{
    public const HALLS = ['BRH', 'GRH'];

    /** The twelve items of PSHS-00-F-RHU-05 Ver02 Rev0, verbatim. All apply to PSHS-CRC. */
    public const ITEMS = [
        1  => 'Ceiling and windows are clean and free from cobwebs',
        2  => 'Floor is clean and dry; aisles/walkways are free of items/clutter',
        3  => 'Electrical appliances and devices are unplugged when not in use',
        4  => 'Beddings are properly arranged and clean',
        5  => 'Study table must be clean and free from unnecessary items',
        6  => 'Cabinet is clean, organized, arranged, and labeled',
        7  => 'Soiled clothes and shoes are kept properly',
        8  => 'Towels are hung properly',
        9  => 'Room is free from bad odor',
        10 => 'Cleaning materials are properly arranged',
        11 => 'Trash is thrown properly; trash bins are empty',
        12 => 'Toilet and sink are clean and free from stain and bad odor.',
    ];

    public const PASSING_AVERAGE = 3.0;
    public const WINDOW_START    = '06:00';
    public const WINDOW_END      = '08:00';

    public const SCORE_LABELS = [4 => 'Very Good', 3 => 'Good', 2 => 'Fair', 1 => 'Needs Improvement'];

    private const ACCESS = ['rh.housekeeping.manage', 'rh.housekeeping.submit', 'rh.housekeeping.view', 'rh.housekeeping.review', 'rh.housekeeping.export'];

    public function __construct(private readonly DigitalSignatureService $signatures) {}

    // ── Access ────────────────────────────────────────────────────────────────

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

    public function canSubmit(User $user): bool
    {
        return $user->isSuperAdmin() || $user->hasAnyPermission(['rh.housekeeping.submit', 'rh.housekeeping.manage']);
    }

    public function canReview(User $user): bool
    {
        return $user->isSuperAdmin() || $user->hasPermission('rh.housekeeping.review');
    }

    public function canExport(User $user): bool
    {
        return $user->isSuperAdmin() || $user->hasAnyPermission(['rh.housekeeping.export', 'rh.housekeeping.review', 'rh.housekeeping.manage']);
    }

    /** Active users who hold $permission through a role. Excludes the Administrator bypass. */
    private function holdersOf(string $permission)
    {
        return User::where('status', '<>', 'inactive')->whereHas(
            'roles',
            fn ($r) => $r->where('name', '<>', 'Administrator')
                ->whereHas('permissions', fn ($p) => $p->where('name', $permission))
        );
    }

    // ── Day / window rules ────────────────────────────────────────────────────

    public function isWorkday(string $date): bool
    {
        return ! Carbon::parse($date)->isWeekend();
    }

    /** Today on a weekday, otherwise the Friday just gone. */
    public function defaultDate(?Carbon $now = null): string
    {
        $d = ($now ?? now())->copy();
        while ($d->isWeekend()) {
            $d->subDay();
        }

        return $d->toDateString();
    }

    public function withinWindow(Carbon $at, string $date): bool
    {
        $tz = config('app.timezone');

        return $at->gte(Carbon::parse("$date " . self::WINDOW_START, $tz)) && $at->lte(Carbon::parse("$date " . self::WINDOW_END, $tz));
    }

    // ── Scoring ──────────────────────────────────────────────────────────────

    /**
     * @param  array<int|string, mixed>  $scores  item number => 1..4
     * @return array{scores:array<string,int>, total:int, average:float, passed:bool}
     */
    public function score(array $scores): array
    {
        $clean   = [];
        $missing = [];
        foreach (array_keys(self::ITEMS) as $n) {
            $v = $scores[$n] ?? $scores["item_$n"] ?? null;
            if (! is_numeric($v) || (int) $v != $v || (int) $v < 1 || (int) $v > 4) {
                $missing[] = $n;
                continue;
            }
            $clean["item_$n"] = (int) $v;
        }

        if ($missing) {
            throw ValidationException::withMessages([
                'scores' => 'Score every item from 1 to 4. Missing: item ' . implode(', ', $missing) . '.',
            ]);
        }

        $total   = array_sum($clean);
        $average = round($total / count($clean), 2);

        return ['scores' => $clean, 'total' => $total, 'average' => $average, 'passed' => $average >= self::PASSING_AVERAGE];
    }

    // ── Rooms and batch ──────────────────────────────────────────────────────

    public function rooms(string $hall)
    {
        return RhRoom::where('residence_hall', $hall)->where('status', 'active')
            ->orderByRaw('CAST(room_number AS UNSIGNED), room_number')->get();
    }

    public function batchFor(string $hall, string $date): RhHousekeepingBatch
    {
        return RhHousekeepingBatch::firstOrCreate(
            ['residence_hall' => $hall, 'batch_date' => $date],
            ['status' => RhHousekeepingBatch::DRAFT, 'cycle' => 1],
        );
    }

    /** People who may be named as the inspecting Dorm In-Charge: active Dorm Managers of the hall. */
    public function inspectors(string $hall)
    {
        return RhClinicReferrer::where('is_active', true)
            ->where('role_label', 'Dorm Manager')
            ->where(fn ($q) => $q->whereNull('residence_hall')->orWhere('residence_hall', $hall))
            ->orderBy('name')->get(['id', 'name', 'role_label']);
    }

    private function assertHallAndDay(User $actor, string $hall, string $date): void
    {
        if (! in_array($hall, self::HALLS, true) || ! $this->canAccessHall($actor, $hall)) {
            abort(404);
        }
        if (! $this->isWorkday($date)) {
            throw ValidationException::withMessages(['date' => 'The checklist is done Monday to Friday only.']);
        }
        if (Carbon::parse($date)->isFuture() && ! Carbon::parse($date)->isToday()) {
            throw ValidationException::withMessages(['date' => 'You cannot fill in the checklist for a future date.']);
        }
    }

    public function saveRoom(User $actor, string $hall, string $date, int $roomId, array $scores): RhHousekeepingCheck
    {
        if (! $this->canSubmit($actor)) {
            abort(403);
        }
        $this->assertHallAndDay($actor, $hall, $date);

        $room = RhRoom::where('id', $roomId)->where('residence_hall', $hall)->where('status', 'active')->first()
            ?? throw ValidationException::withMessages(['room' => 'That room is not in this hall.']);
        $result = $this->score($scores);

        return DB::transaction(function () use ($actor, $hall, $date, $room, $result) {
            $batch = RhHousekeepingBatch::where('residence_hall', $hall)->where('batch_date', $date)->lockForUpdate()->first()
                ?? $this->batchFor($hall, $date);

            if (! $batch->isEditable()) {
                throw ValidationException::withMessages(['status' => 'This day has been submitted and cannot be changed.']);
            }

            $existing = RhHousekeepingCheck::where('rh_room_id', $room->id)->where('check_date', $date)->first();
            if ($batch->status === RhHousekeepingBatch::RETURNED && ! $existing?->is_returned) {
                throw ValidationException::withMessages(['status' => 'Only the rooms the SSD Chief returned can be corrected.']);
            }

            return RhHousekeepingCheck::updateOrCreate(
                ['rh_room_id' => $room->id, 'check_date' => $date],
                [
                    'batch_id'      => $batch->id,
                    'inspected_by'  => $actor->id,
                    'scores'        => $result['scores'],
                    'total_score'   => $result['total'],
                    'average_score' => $result['average'],
                    'passed'        => $result['passed'],
                    'is_returned'   => false,   // corrected; the Chief's remark stays on the row until resubmission
                ]
            );
        });
    }

    // ── Submit (Dorm Assistant) ───────────────────────────────────────────────

    public function submit(User $actor, string $hall, string $date, int $inspectorId, ?string $pin): RhHousekeepingBatch
    {
        if (! $this->canSubmit($actor)) {
            abort(403);
        }
        $this->assertHallAndDay($actor, $hall, $date);

        $inspector = $this->inspectors($hall)->firstWhere('id', $inspectorId)
            ?? throw ValidationException::withMessages(['inspector' => 'Choose the Dorm In-Charge who inspected the rooms.']);

        $this->signatures->assertSigningPin($actor, $pin);

        $batch = DB::transaction(function () use ($actor, $hall, $date, $inspector) {
            $batch = RhHousekeepingBatch::where('residence_hall', $hall)->where('batch_date', $date)->lockForUpdate()->first()
                ?? throw ValidationException::withMessages(['status' => 'No rooms have been scored for this day yet.']);

            if (! $batch->isEditable()) {
                throw ValidationException::withMessages(['status' => 'This day has already been submitted.']);
            }

            $rooms  = $this->rooms($hall);
            $checks = RhHousekeepingCheck::where('batch_id', $batch->id)->get()->keyBy('rh_room_id');
            $todo   = $rooms->filter(fn ($r) => ! $checks->has($r->id))->pluck('room_number');
            if ($todo->isNotEmpty()) {
                throw ValidationException::withMessages(['status' => 'Score every room before submitting. Not yet done: Room ' . $todo->implode(', Room ') . '.']);
            }
            $pending = $checks->filter->is_returned->keys();
            if ($pending->isNotEmpty()) {
                throw ValidationException::withMessages(['status' => 'Correct the rooms the SSD Chief returned before resubmitting.']);
            }

            $now = now();
            $batch->update([
                'status'                   => RhHousekeepingBatch::SUBMITTED,
                'cycle'                    => $batch->status === RhHousekeepingBatch::RETURNED ? $batch->cycle + 1 : $batch->cycle,
                'inspected_by_referrer_id' => $inspector->id,
                'inspected_by_name'        => $inspector->name,
                'submitted_by'             => $actor->id,
                'submitted_at'             => $now,
                'is_late'                  => ! $this->withinWindow($now, $date),
                'submit_pin_verified'      => ! empty($actor->signature_pin),
            ]);

            return $batch;
        });

        $this->notifyChiefs($batch);

        return $batch;
    }

    // ── Review (SSD Chief) ────────────────────────────────────────────────────

    public function conform(User $actor, int $batchId, ?string $remarks, ?string $pin, ?User $authority = null): RhHousekeepingBatch
    {
        $authority ??= $actor;   // who holds the reviewer role: the covered approver under a delegation
        $this->assertReviewer($authority);
        $this->signatures->assertSigningPin($actor, $pin);

        $batch = DB::transaction(function () use ($actor, $authority, $batchId, $remarks) {
            $batch = RhHousekeepingBatch::lockForUpdate()->findOrFail($batchId);
            $this->assertReviewable($authority, $batch, $actor);

            $batch->update([
                'status'              => RhHousekeepingBatch::CONFORMED,
                'reviewed_by'         => $actor->id,
                'reviewed_at'         => now(),
                'review_remarks'      => filled($remarks) ? trim($remarks) : null,
                'review_pin_verified' => ! empty($actor->signature_pin),
            ]);

            return $batch;
        });

        $this->notifySubmitter($batch, 'approved', null);

        return $batch;
    }

    /**
     * @param  array<int, string>  $remarksByRoom  room id => remark (a remark is required for every returned room)
     */
    public function returnRooms(User $actor, int $batchId, array $remarksByRoom, ?string $overall = null, ?User $authority = null): RhHousekeepingBatch
    {
        $authority ??= $actor;
        $this->assertReviewer($authority);

        $remarksByRoom = array_filter(array_map(fn ($r) => is_string($r) ? trim($r) : '', $remarksByRoom), fn ($r) => $r !== '');
        if (! $remarksByRoom) {
            throw ValidationException::withMessages(['rooms' => 'Pick at least one room to return and give a remark for it.']);
        }

        $batch = DB::transaction(function () use ($actor, $authority, $batchId, $remarksByRoom, $overall) {
            $batch = RhHousekeepingBatch::lockForUpdate()->findOrFail($batchId);
            $this->assertReviewable($authority, $batch, $actor);

            $checks = RhHousekeepingCheck::where('batch_id', $batch->id)->whereIn('rh_room_id', array_keys($remarksByRoom))->get();
            if ($checks->count() !== count($remarksByRoom)) {
                throw ValidationException::withMessages(['rooms' => 'One of those rooms is not part of this batch.']);
            }
            foreach ($checks as $check) {
                $check->update(['is_returned' => true, 'return_remarks' => $remarksByRoom[$check->rh_room_id]]);
            }

            $batch->update([
                'status'         => RhHousekeepingBatch::RETURNED,
                'reviewed_by'    => $actor->id,
                'reviewed_at'    => now(),
                'review_remarks' => filled($overall) ? trim($overall) : null,
            ]);

            return $batch;
        });

        $rooms = RhRoom::whereIn('id', array_keys($remarksByRoom))->pluck('room_number')->map(fn ($n) => "Room $n")->implode(', ');
        $this->notifySubmitter($batch, 'returned', $rooms . ($overall ? ' — ' . $overall : ''));

        return $batch;
    }

    /** Inbox "Return": every room of the day goes back with the same reason (the review page returns single rooms). */
    public function returnAll(User $actor, int $batchId, string $reason, ?User $authority = null): RhHousekeepingBatch
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'Give a reason for returning the batch.']);
        }
        $rooms = RhHousekeepingCheck::where('batch_id', $batchId)->pluck('rh_room_id')->all();

        return $this->returnRooms($actor, $batchId, array_fill_keys($rooms, $reason), $reason, $authority);
    }

    private function assertReviewer(User $actor): void
    {
        if (! $this->canReview($actor)) {
            abort(403);
        }
    }

    /** $signer is the person actually acting when that is a delegate: they may not review a batch they submitted either. */
    private function assertReviewable(User $actor, RhHousekeepingBatch $batch, ?User $signer = null): void
    {
        if ($signer && $signer->id !== $actor->id && $batch->submitted_by === $signer->id) {
            throw ValidationException::withMessages(['status' => 'You submitted this batch, so someone else must review it.']);
        }
        if (! $this->canAccessHall($actor, $batch->residence_hall)) {
            abort(404);
        }
        if ($batch->status !== RhHousekeepingBatch::SUBMITTED) {
            throw ValidationException::withMessages(['status' => 'This batch is not waiting for review.']);
        }
        if ($batch->submitted_by === $actor->id) {
            throw ValidationException::withMessages(['status' => 'You submitted this batch, so someone else must review it.']);
        }
    }

    // ── Notices ───────────────────────────────────────────────────────────────

    public function summary(RhHousekeepingBatch $batch): array
    {
        $checks = $batch->checks()->get();

        return [
            'rooms'   => $checks->count(),
            'passed'  => $checks->where('passed', true)->count(),
            'needs'   => $checks->where('passed', false)->count(),
            'average' => $checks->count() ? round((float) $checks->avg('average_score'), 2) : null,
        ];
    }

    private function reviewUrl(RhHousekeepingBatch $batch): string
    {
        return route('rh.housekeeping.review', ['hall' => $batch->residence_hall, 'date' => $batch->batch_date->toDateString()]);
    }

    private function notifyChiefs(RhHousekeepingBatch $batch): void
    {
        $s     = $this->summary($batch);
        $day   = $batch->batch_date->format('D, M j');
        $url   = $this->reviewUrl($batch);
        $lead  = "{$batch->residence_hall} submitted the Good Housekeeping Checklist for {$day}: {$s['rooms']} room(s), {$s['needs']} needing improvement.";
        $title = ($batch->cycle > 1 ? 'Resubmitted' : 'Submitted') . ": Good Housekeeping Checklist {$batch->residence_hall} {$day}";

        foreach ($this->holdersOf('rh.housekeeping.review')->get() as $chief) {
            if ($chief->rh_hall && $chief->rh_hall !== $batch->residence_hall) {
                continue;
            }
            NotificationService::notifyUser($chief, 'Good Housekeeping Checklist', "{$batch->residence_hall} {$day}", 'Waiting for your review', $url, "{$s['rooms']} rooms · average {$s['average']}");
            $this->mail($chief, $title, $lead, [
                ['label' => 'Hall', 'value' => $batch->residence_hall],
                ['label' => 'Date', 'value' => $batch->batch_date->format('l, F j, Y')],
                ['label' => 'Rooms', 'value' => (string) $s['rooms']],
                ['label' => 'Average of all rooms', 'value' => (string) $s['average']],
                ['label' => 'Needs improvement', 'value' => (string) $s['needs']],
                ['label' => 'Inspected by', 'value' => (string) $batch->inspected_by_name],
            ], $url, 'Open the review');
        }
    }

    private function notifySubmitter(RhHousekeepingBatch $batch, string $outcome, ?string $remarks): void
    {
        $user = $batch->submitter;
        if (! $user) {
            return;
        }
        $day = $batch->batch_date->format('D, M j');
        $url = route('rh.housekeeping.index', ['hall' => $batch->residence_hall, 'date' => $batch->batch_date->toDateString()]);

        NotificationService::notifyUser(
            $user, 'Good Housekeeping Checklist', "{$batch->residence_hall} {$day}",
            $outcome === 'approved' ? 'Conformed by the SSD Chief' : 'Returned — rooms to correct', $url, $remarks,
        );
        ApprovalDecisionNotifier::send(
            $user, 'Good Housekeeping Checklist', "{$batch->residence_hall} {$day}", $outcome,
            [['label' => 'Hall', 'value' => $batch->residence_hall], ['label' => 'Date', 'value' => $batch->batch_date->format('l, F j, Y')]],
            $outcome === 'returned' ? $remarks : $batch->review_remarks, $url,
        );
    }

    private function mail(User $to, string $title, string $lead, array $rows, string $url, string $button): void
    {
        if (! $to->email) {
            return;
        }
        DB::afterCommit(function () use ($to, $title, $lead, $rows, $url, $button) {
            try {
                NotifyMail::to($to, 'approvals')->queue(new RhHousekeepingBatchMail($to, $title, $lead, $rows, $url, $button));
            } catch (\Throwable $e) {
                report($e);
            }
        });
    }

    // ── 8:00 AM missed-day reminder ───────────────────────────────────────────

    /**
     * Tells the SSD Chief which halls have no submitted checklist yet today. Monday–Friday only, once per hall per day.
     *
     * @return array{date:string, halls:int, notified:int}
     */
    public function sendMissedReminder(?string $date = null): array
    {
        $date ??= now()->toDateString();
        if (! $this->isWorkday($date)) {
            return ['date' => $date, 'halls' => 0, 'notified' => 0];
        }

        $missed = collect();
        foreach (self::HALLS as $hall) {
            if ($this->rooms($hall)->isEmpty()) {
                continue;
            }
            $batch = $this->batchFor($hall, $date);
            if (in_array($batch->status, [RhHousekeepingBatch::SUBMITTED, RhHousekeepingBatch::CONFORMED], true) || $batch->reminded_at) {
                continue;
            }
            $missed->put($hall, $batch);
        }

        if ($missed->isEmpty()) {
            return ['date' => $date, 'halls' => 0, 'notified' => 0];
        }

        $day      = Carbon::parse($date)->format('D, M j');
        $notified = 0;
        foreach ($this->holdersOf('rh.housekeeping.review')->get() as $chief) {
            $halls = $chief->rh_hall ? array_values(array_intersect([$chief->rh_hall], $missed->keys()->all())) : $missed->keys()->all();
            if (! $halls) {
                continue;
            }
            $list = implode(' and ', $halls);
            $url  = route('rh.housekeeping.review', ['date' => $date]);
            NotificationService::notifyUser($chief, 'Good Housekeeping Checklist', $day, "Not yet submitted: {$list}", $url);
            $this->mail($chief, "Not yet submitted: Good Housekeeping Checklist {$day}",
                "No Good Housekeeping Checklist has been submitted for {$list} as of 8:00 AM on {$day}.",
                [['label' => 'Date', 'value' => Carbon::parse($date)->format('l, F j, Y')], ['label' => 'Hall(s)', 'value' => $list]], $url, 'Open the review');
            $notified++;
        }

        if ($notified > 0) {
            foreach ($missed as $batch) {
                $batch->forceFill(['reminded_at' => now()])->save();
            }
        }

        return ['date' => $date, 'halls' => $missed->count(), 'notified' => $notified];
    }

    // ── Weekly summary (the paper form: one sheet per room, Monday–Friday) ────

    /**
     * @return array{hall:string, week_start:string, days:array<int, array{date:string, label:string, status:?string, inspected_by:?string, conformed_by:?string, signature:?string}>, rooms:array}
     */
    public function weekly(string $hall, string $anyDateInWeek, bool $withSignatures = false): array
    {
        $start = Carbon::parse($anyDateInWeek)->startOfWeek(Carbon::MONDAY);
        $dates = collect(range(0, 4))->map(fn ($i) => $start->copy()->addDays($i)->toDateString());

        $batches = RhHousekeepingBatch::with('reviewer:id,name')->where('residence_hall', $hall)
            ->whereIn('batch_date', $dates)->get()->keyBy(fn ($b) => $b->batch_date->toDateString());

        $rooms  = $this->rooms($hall);
        $checks = RhHousekeepingCheck::whereIn('rh_room_id', $rooms->pluck('id'))->whereIn('check_date', $dates)->get()
            ->groupBy('rh_room_id')->map(fn ($g) => $g->keyBy(fn ($c) => $c->check_date->toDateString()));

        $days = $dates->map(function ($d) use ($batches, $withSignatures) {
            $b = $batches->get($d);
            $signed = $b?->status === RhHousekeepingBatch::CONFORMED;

            return [
                'date'         => $d,
                'label'        => Carbon::parse($d)->format('l'),
                'status'       => $b?->status,
                'inspected_by' => $b && $b->status !== RhHousekeepingBatch::DRAFT ? $b->inspected_by_name : null,
                'conformed_by' => $signed ? $b->reviewer?->name : null,
                'conformed_at' => $signed ? $b->reviewed_at?->format('M j, Y g:i A') : null,
                'signature'    => $signed && $withSignatures && $b->reviewer ? $this->signatures->getSignatureDataUri($b->reviewer) : null,
            ];
        })->values()->all();

        $out = $rooms->map(function ($room) use ($checks, $dates, $batches) {
            $mine = $checks->get($room->id, collect());

            return [
                'id'          => $room->id,
                'room_number' => $room->room_number,
                'days'        => $dates->map(function ($d) use ($mine, $batches) {
                    $c = $mine->get($d);
                    $status = $batches->get($d)?->status;
                    // Draft scores stay private to the Dorm Assistant until the day is submitted.
                    if (! $c || $status === RhHousekeepingBatch::DRAFT || $status === null) {
                        return null;
                    }

                    return [
                        'scores'  => $c->scores, 'total' => (float) $c->total_score, 'average' => (float) $c->average_score,
                        'passed'  => (bool) $c->passed, 'returned' => (bool) $c->is_returned,
                    ];
                })->values()->all(),
            ];
        })->values()->all();

        return ['hall' => $hall, 'week_start' => $start->toDateString(), 'days' => $days, 'rooms' => $out];
    }
}

<?php

namespace App\Services\WorkSubstitution;

use App\Models\ALP\AlpProgramCycle;
use App\Models\ALP\AlpSession;
use App\Models\DigitalSignature;
use App\Models\FacultyLoading\ClassSchedule;
use App\Models\HR\LeaveApplication;
use App\Models\Office;
use App\Models\User;
use App\Models\WorkSubstitution\WorkSubstitutionPlan;
use App\Models\WorkSubstitution\WorkSubstitutionPlanPeriod;
use App\Services\ClassRecord\ClassRecordSignoffService;
use App\Services\DigitalSignatureService;
use App\Services\FacultyLoading\SchedulingConstants;
use App\Services\NotificationService;
use App\Services\TeacherAttendanceService;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * PSHS-00-F-HRU-34 Work Substitution Plan. The teacher files a plan for the classes they will miss,
 * signs it with their PIN on submit, and the unit head (CID Chief when the teacher heads the unit)
 * approves it with theirs. Once approved the plan drives teacher attendance: the absent teacher is
 * excused for the covered classes and the substitute's tap counts (TeacherAttendanceService).
 */
class WorkSubstitutionPlanService
{
    /** Plans may be filed for today or the previous day (a same-day emergency, filed after the fact). */
    public const BACKDATE_DAYS = 1;

    /** Who can be asked to cover a class: any active teaching employee. */
    public const SUBSTITUTE_CATEGORIES = ['Plantilla Teaching', 'COS Teaching'];

    public function __construct(
        private readonly DigitalSignatureService $signatures,
        private readonly TeacherAttendanceService $attendance,
        private readonly ClassRecordSignoffService $signoff,
    ) {}

    // ── Approver & authorization ────────────────────────────────────────────────

    /** @return array{0: ?User, 1: string} the supervisor who approves this teacher's plans, and the title printed for them */
    public function resolveApprover(User $teacher): array
    {
        $headId = $teacher->office_id ? (int) Office::whereKey($teacher->office_id)->value('unit_head') : 0;
        $head = ($headId && $headId !== (int) $teacher->id) ? User::whereKey($headId)->where('status', '<>', 'inactive')->first() : null;

        if ($head) {
            return [$head, 'Supervisor'];
        }

        $chief = $this->signoff->cidChiefForSchoolYear(null);

        return ($chief && (int) $chief->id !== (int) $teacher->id) ? [$chief, 'CID Chief'] : [null, ''];
    }

    public function canView(WorkSubstitutionPlan $plan, User $user): bool
    {
        return $user->isSuperAdmin()
            || $user->hasPermission('wsp.view_all')
            || (int) $plan->teacher_id === (int) $user->id
            || (int) $plan->approver_user_id === (int) $user->id
            || ($plan->status === WorkSubstitutionPlan::STATUS_APPROVED
                && $plan->periods()->where(fn ($q) => $q
                    ->where('substitute_user_id', $user->id)
                    ->orWhereHas('alpCycle', fn ($c) => $c->where('coordinator_id', $user->id)))->exists());
    }

    public function canEdit(WorkSubstitutionPlan $plan, User $user): bool
    {
        return $plan->isEditable() && ((int) $plan->teacher_id === (int) $user->id || $user->isSuperAdmin());
    }

    public function canApprove(WorkSubstitutionPlan $plan, User $user): bool
    {
        return $plan->status === WorkSubstitutionPlan::STATUS_SUBMITTED
            && ((int) $plan->approver_user_id === (int) $user->id || $user->isSuperAdmin());
    }

    public function canCancel(WorkSubstitutionPlan $plan, User $user): bool
    {
        if ($plan->status === WorkSubstitutionPlan::STATUS_CANCELLED) {
            return false;
        }
        if ((int) $plan->teacher_id !== (int) $user->id && ! $user->isSuperAdmin()) {
            return false;
        }

        // An approved plan can only be withdrawn while none of its classes has started.
        return $plan->status !== WorkSubstitutionPlan::STATUS_APPROVED
            || ! $plan->periods()->whereDate('date', '<', today())->exists();
    }

    public function canMarkAccomplished(WorkSubstitutionPlanPeriod $period, User $user): bool
    {
        $plan = $period->plan;

        return $plan->status === WorkSubstitutionPlan::STATUS_APPROVED
            && ($user->isSuperAdmin()
                || (int) $period->substitute_user_id === (int) $user->id
                || (int) $plan->teacher_id === (int) $user->id
                || (int) $plan->approver_user_id === (int) $user->id);
    }

    /** @return \Illuminate\Database\Eloquent\Builder<User> */
    public function substitutePool()
    {
        return User::employees()->where('status', '<>', 'inactive')->whereIn('emp_category', self::SUBSTITUTE_CATEGORIES);
    }

    // ── Candidate periods (auto-fill from Faculty Loading) ──────────────────────

    /**
     * The teacher's classes on a date (effective Adjusted-Day times), plus any ALP they advise that meets
     * then, that overlap the absence window.
     *
     * @return Collection<int,array<string,mixed>>
     */
    public function candidatePeriods(User $teacher, string $date, ?string $from = null, ?string $to = null): Collection
    {
        return $this->attendance->effectiveSchedulesForDate($teacher->id, Carbon::parse($date))
            ->map(fn (ClassSchedule $s) => $this->periodFromSchedule($s, $date))
            ->toBase()
            ->concat($this->alpPeriods($teacher, $date))
            ->filter(fn (array $p) => (! $to || $p['start_time'] < $to) && (! $from || $p['end_time'] > $from))
            ->sortBy('start_time')
            ->values();
    }

    /**
     * ALP sessions the user advises on a date. An ALP has no class schedule: it meets in the campus
     * Wednesday ALP window, or on any date that has a session logged for it.
     *
     * @return Collection<int,array<string,mixed>>
     */
    private function alpPeriods(User $adviser, string $date): Collection
    {
        $cycles = AlpProgramCycle::with('program:id,name')
            ->where('adviser_id', $adviser->id)
            ->whereNull('closed_at')
            ->whereHas('schoolYear', fn ($q) => $q->where('is_current', true))
            ->get();

        if ($cycles->isEmpty()) {
            return collect();
        }

        $sessions = AlpSession::whereIn('alp_program_cycle_id', $cycles->pluck('id'))
            ->whereDate('session_date', $date)->get()->keyBy('alp_program_cycle_id');
        $isWednesday = Carbon::parse($date)->isWednesday();
        $window = SchedulingConstants::setting('WEDNESDAY_ALP');

        return $cycles
            ->filter(fn (AlpProgramCycle $c) => $isWednesday || $sessions->has($c->id))
            ->map(fn (AlpProgramCycle $c) => [
                'date' => $date,
                'class_schedule_id' => null,
                'alp_program_cycle_id' => $c->id,
                'section_id' => null,
                'subject_id' => null,
                'classroom_id' => null,
                'section_label' => "ALP – {$c->program->name}",
                'room_label' => $sessions->get($c->id)?->venue,
                'start_time' => substr((string) ($sessions->get($c->id)?->start_time ?? $window['start']), 0, 5),
                'end_time' => substr((string) ($sessions->get($c->id)?->end_time ?? $window['end']), 0, 5),
                'subject_name' => null,
            ])
            ->values();
    }

    private function periodFromSchedule(ClassSchedule $s, string $date): array
    {
        return [
            'date' => $date,
            'class_schedule_id' => $s->id,
            'alp_program_cycle_id' => null,
            'section_id' => $s->section_id,
            'subject_id' => $s->subject_id,
            'classroom_id' => $s->classroom_id,
            'section_label' => $s->section ? "Grade {$s->section->levelid} {$s->section->sectionname}" : '—',
            'room_label' => $s->classroom?->name,
            'start_time' => substr((string) $s->start_time, 0, 5),
            'end_time' => substr((string) $s->end_time, 0, 5),
            'subject_name' => $s->subject?->name,
        ];
    }

    // ── Save (draft / returned) ─────────────────────────────────────────────────

    /**
     * Creates or replaces a plan's header and period rows. Class-linked rows take their section, room
     * and effective times from the teacher's loading, not from the request. ALP rows take only the
     * program name from the system; their time and venue vary, so the teacher's entry stands.
     *
     * @param  array{reason:string, periods:array<int,array<string,mixed>>}  $data
     */
    public function save(User $teacher, array $data, ?WorkSubstitutionPlan $plan = null): WorkSubstitutionPlan
    {
        if ($plan && ! $plan->isEditable()) {
            throw ValidationException::withMessages(['plan' => 'This plan can no longer be edited.']);
        }

        $periods = $this->normalisePeriods($plan?->teacher ?? $teacher, $data['periods']);
        $this->assertPeriodsValid($plan?->teacher ?? $teacher, $periods, $plan?->id);

        return DB::transaction(function () use ($teacher, $data, $plan, $periods) {
            if ($plan) {
                $plan->update(['reason' => $data['reason']]);
                $plan->periods()->delete();
            } else {
                $plan = WorkSubstitutionPlan::create([
                    'teacher_id' => $teacher->id,
                    'school_year_id' => \App\Models\FacultyLoading\SchoolYear::where('is_current', true)->value('id'),
                    'reason' => $data['reason'],
                    'status' => WorkSubstitutionPlan::STATUS_DRAFT,
                ]);
            }

            foreach ($periods as $row) {
                $plan->periods()->create($row);
            }

            return $plan->fresh('periods');
        });
    }

    /** @return array<int,array<string,mixed>> rows ready for create() */
    private function normalisePeriods(User $teacher, array $periods): array
    {
        $rows = [];
        foreach (array_values($periods) as $i => $p) {
            $row = [
                'date' => Carbon::parse($p['date'])->toDateString(),
                'class_schedule_id' => null,
                'alp_program_cycle_id' => null,
                'section_id' => null,
                'subject_id' => null,
                'classroom_id' => null,
                'section_label' => trim((string) ($p['section_label'] ?? '')),
                'room_label' => ($p['room_label'] ?? null) ?: null,
                'start_time' => $this->hms($p['start_time']),
                'end_time' => $this->hms($p['end_time']),
                'substitute_user_id' => (int) $p['substitute_user_id'],
                'activities' => trim((string) $p['activities']),
                'expected_output' => trim((string) $p['expected_output']),
            ];

            if (! empty($p['class_schedule_id'])) {
                $schedule = $this->attendance->effectiveSchedulesForDate($teacher->id, Carbon::parse($row['date']))
                    ->firstWhere('id', (int) $p['class_schedule_id']);
                if (! $schedule) {
                    throw ValidationException::withMessages([
                        "periods.$i.class_schedule_id" => 'That class is not one of your classes on this date.',
                    ]);
                }
                $row = array_merge($row, $this->periodFromSchedule($schedule, $row['date']));
                $row['start_time'] = $this->hms($row['start_time']);
                $row['end_time'] = $this->hms($row['end_time']);
                unset($row['subject_name']);
            } elseif (! empty($p['alp_program_cycle_id'])) {
                $alp = $this->alpPeriods($teacher, $row['date'])->firstWhere('alp_program_cycle_id', (int) $p['alp_program_cycle_id']);
                if (! $alp) {
                    throw ValidationException::withMessages([
                        "periods.$i.alp_program_cycle_id" => 'That is not an ALP you advise on this date.',
                    ]);
                }
                $row['alp_program_cycle_id'] = $alp['alp_program_cycle_id'];
                $row['section_label'] = $alp['section_label'];
            } elseif ($row['section_label'] === '') {
                throw ValidationException::withMessages(["periods.$i.section_label" => 'Enter the grade and section.']);
            }

            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * Date window, time order, substitute eligibility and clashes. Throws on the first failing set.
     *
     * @param  array<int,array<string,mixed>>  $rows
     */
    private function assertPeriodsValid(User $teacher, array $rows, ?int $ignorePlanId): void
    {
        $errors = [];
        $earliest = today()->subDays(self::BACKDATE_DAYS);

        if (empty($rows)) {
            throw ValidationException::withMessages(['periods' => 'Add at least one class to cover.']);
        }

        foreach ($rows as $i => $row) {
            if (Carbon::parse($row['date'])->lt($earliest)) {
                $errors["periods.$i.date"] = 'Plans can only be filed for today or yesterday onwards.';
            }
            if ($row['start_time'] >= $row['end_time']) {
                $errors["periods.$i.end_time"] = 'End time must be after the start time.';
            }
            if ((int) $row['substitute_user_id'] === (int) $teacher->id) {
                $errors["periods.$i.substitute_user_id"] = 'You cannot substitute for yourself.';
                continue;
            }

            $substitute = $this->substitutePool()->find($row['substitute_user_id']);
            if (! $substitute) {
                $errors["periods.$i.substitute_user_id"] = 'Choose an active teacher as substitute.';
                continue;
            }

            if ($clash = $this->substituteClash($substitute, $row, $ignorePlanId, $rows, $i)) {
                $errors["periods.$i.substitute_user_id"] = $clash;
            }
            if ($row['class_schedule_id'] && $this->alreadyCovered($row, $ignorePlanId)) {
                $errors["periods.$i.class_schedule_id"] = 'This class is already covered by another plan.';
            }
            if ($row['alp_program_cycle_id'] && $this->alreadyCovered($row, $ignorePlanId, 'alp_program_cycle_id')) {
                $errors["periods.$i.alp_program_cycle_id"] = 'This ALP session is already covered by another plan.';
            }
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    private function substituteClash(User $substitute, array $row, ?int $ignorePlanId, array $allRows, int $index): ?string
    {
        $date = Carbon::parse($row['date']);

        $own = $this->attendance->effectiveSchedulesForDate($substitute->id, $date)
            ->first(fn (ClassSchedule $s) => $s->start_time < $row['end_time'] && $s->end_time > $row['start_time']);
        if ($own) {
            return "{$substitute->name} already has a class at that time ("
                .substr((string) $own->start_time, 0, 5).'–'.substr((string) $own->end_time, 0, 5).').';
        }

        $other = WorkSubstitutionPlanPeriod::where('substitute_user_id', $substitute->id)
            ->whereDate('date', $row['date'])
            ->where('start_time', '<', $row['end_time'])->where('end_time', '>', $row['start_time'])
            ->whereHas('plan', fn ($q) => $q
                ->whereIn('status', [WorkSubstitutionPlan::STATUS_SUBMITTED, WorkSubstitutionPlan::STATUS_APPROVED])
                ->when($ignorePlanId, fn ($qq) => $qq->where('id', '<>', $ignorePlanId)))
            ->exists();
        if ($other) {
            return "{$substitute->name} is already covering another class at that time.";
        }

        // Two rows of this same plan putting one substitute in two places at once.
        foreach ($allRows as $j => $r) {
            if ($j < $index && (int) $r['substitute_user_id'] === (int) $substitute->id && $r['date'] === $row['date']
                && $r['start_time'] < $row['end_time'] && $r['end_time'] > $row['start_time']) {
                return "{$substitute->name} is assigned to two classes at the same time.";
            }
        }

        return null;
    }

    private function alreadyCovered(array $row, ?int $ignorePlanId, string $column = 'class_schedule_id'): bool
    {
        return WorkSubstitutionPlanPeriod::where($column, $row[$column])
            ->whereDate('date', $row['date'])
            ->whereHas('plan', fn ($q) => $q
                ->whereIn('status', [WorkSubstitutionPlan::STATUS_SUBMITTED, WorkSubstitutionPlan::STATUS_APPROVED])
                ->when($ignorePlanId, fn ($qq) => $qq->where('id', '<>', $ignorePlanId)))
            ->exists();
    }

    /**
     * Substitutes who are on approved leave, or who advise an ALP of their own at that time. Warnings, not
     * blocks: an adviser can take two ALP groups together.
     */
    public function warnings(WorkSubstitutionPlan $plan): array
    {
        $plan->loadMissing('periods.substitute:id,name');
        $warnings = [];

        foreach ($plan->periods->groupBy('substitute_user_id') as $subId => $periods) {
            $leaves = LeaveApplication::where('user_id', $subId)->where('status', 'approved')->get();
            foreach ($periods as $period) {
                $date = $period->date->toDateString();
                if ($leaves->contains(fn (LeaveApplication $l) => in_array($date, $l->leaveDates(), true))) {
                    $warnings[] = "{$period->substitute->name} is on approved leave on ".$period->date->format('M j, Y').'.';
                }
                foreach ($this->alpPeriods($period->substitute, $date) as $own) {
                    if ($this->hms($own['start_time']) < $period->end_time && $this->hms($own['end_time']) > $period->start_time) {
                        $warnings[] = "{$period->substitute->name} also advises {$own['section_label']} at that time on ".$period->date->format('M j, Y').'.';
                    }
                }
            }
        }

        return array_values(array_unique($warnings));
    }

    // ── Workflow ────────────────────────────────────────────────────────────────

    public function submit(WorkSubstitutionPlan $plan, User $user, ?string $pin): WorkSubstitutionPlan
    {
        if (! $this->canEdit($plan, $user)) {
            throw ValidationException::withMessages(['plan' => 'Only the teacher can submit a draft or returned plan.']);
        }

        $teacher = $plan->teacher;
        $plan->load('periods');
        $this->assertPeriodsValid($teacher, $this->periodRows($plan), $plan->id);

        [$approver, $position] = $this->resolveApprover($teacher);
        if (! $approver) {
            throw ValidationException::withMessages(['plan' => 'No supervisor is set for your unit. Please contact HR or MIS.']);
        }

        $this->signatures->assertSigningPin($user, $pin);

        DB::transaction(function () use ($plan, $user, $approver, $position) {
            $plan->update([
                'status' => WorkSubstitutionPlan::STATUS_SUBMITTED,
                'approver_user_id' => $approver->id,
                'approver_position' => $position,
                'submitted_at' => now(),
                'returned_by_id' => null,
                'returned_at' => null,
                'returned_reason' => null,
            ]);
            $this->sign($plan, $user, WorkSubstitutionPlan::STAGE_PREPARED);
        });

        NotificationService::notifyUser(
            $approver, 'Work Substitution Plan', $this->label($plan),
            'Awaiting your approval', route('approvals.inbox'),
        );

        return $plan->fresh();
    }

    public function approve(WorkSubstitutionPlan $plan, User $user, ?string $pin, ?User $authority = null): WorkSubstitutionPlan
    {
        $authority ??= $user;   // who holds the stage: the covered approver under a delegation
        if (! $this->canApprove($plan, $authority)) {
            throw ValidationException::withMessages(['plan' => 'You cannot approve this plan.']);
        }

        $this->signatures->assertSigningPin($user, $pin);

        DB::transaction(function () use ($plan, $user) {
            $plan->update([
                'status' => WorkSubstitutionPlan::STATUS_APPROVED,
                'approved_by_id' => $user->id,
                'approved_at' => now(),
            ]);
            $this->sign($plan, $user, WorkSubstitutionPlan::STAGE_APPROVED);
        });

        $url = route('work-substitution-plans.show', $plan);
        $plan->loadMissing('periods.substitute');
        NotificationService::notifyUser($plan->teacher, 'Work Substitution Plan', $this->label($plan), 'Approved', $url);
        \App\Services\Approvals\ApprovalDecisionNotifier::send($plan->teacher, 'Work Substitution Plan', $this->label($plan), 'approved', url: $url);
        foreach ($plan->periods->pluck('substitute')->unique('id') as $substitute) {
            NotificationService::notifyUser(
                $substitute, 'Work Substitution Plan', $this->label($plan),
                "You are covering classes for {$plan->teacher->name}", $url,
            );
        }

        $plan->loadMissing('periods.alpCycle.coordinator');
        $coordinators = $plan->periods->pluck('alpCycle.coordinator')->filter()->unique('id')
            ->reject(fn (User $c) => in_array($c->id, [$plan->teacher_id, $user->id], true));
        foreach ($coordinators as $coordinator) {
            NotificationService::notifyUser(
                $coordinator, 'Work Substitution Plan', $this->label($plan),
                "An ALP session of {$plan->teacher->name} has an approved substitute", $url,
            );
        }

        return $plan->fresh();
    }

    public function returnToTeacher(WorkSubstitutionPlan $plan, User $user, string $reason, ?User $authority = null): WorkSubstitutionPlan
    {
        $authority ??= $user;   // who holds the stage: the covered approver under a delegation
        if (! $this->canApprove($plan, $authority)) {
            throw ValidationException::withMessages(['plan' => 'You cannot return this plan.']);
        }
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => 'Give a reason for returning the plan.']);
        }

        $plan->update([
            'status' => WorkSubstitutionPlan::STATUS_RETURNED,
            'returned_by_id' => $user->id,
            'returned_at' => now(),
            'returned_reason' => trim($reason),
        ]);

        NotificationService::notifyUser(
            $plan->teacher, 'Work Substitution Plan', $this->label($plan),
            'Returned for revision', route('work-substitution-plans.show', $plan), trim($reason),
        );
        \App\Services\Approvals\ApprovalDecisionNotifier::send($plan->teacher, 'Work Substitution Plan', $this->label($plan), 'returned', remarks: $reason, url: route('work-substitution-plans.pdf', $plan));

        return $plan->fresh();
    }

    public function cancel(WorkSubstitutionPlan $plan, User $user): WorkSubstitutionPlan
    {
        if (! $this->canCancel($plan, $user)) {
            throw ValidationException::withMessages(['plan' => 'This plan can no longer be cancelled.']);
        }

        $wasApproved = $plan->status === WorkSubstitutionPlan::STATUS_APPROVED;
        $plan->update(['status' => WorkSubstitutionPlan::STATUS_CANCELLED, 'cancelled_at' => now()]);

        if ($wasApproved) {
            $plan->loadMissing('periods.substitute');
            foreach ($plan->periods->pluck('substitute')->unique('id') as $substitute) {
                NotificationService::notifyUser(
                    $substitute, 'Work Substitution Plan', $this->label($plan),
                    'Cancelled — you no longer need to cover these classes', route('work-substitution-plans.show', $plan),
                );
            }
        }

        return $plan->fresh();
    }

    /** The substitute's after-class record on the printed form's last two columns. */
    public function markAccomplished(WorkSubstitutionPlanPeriod $period, User $user, bool $accomplished, ?string $remarks): WorkSubstitutionPlanPeriod
    {
        if (! $this->canMarkAccomplished($period, $user)) {
            throw ValidationException::withMessages(['period' => 'You cannot update this class.']);
        }

        $period->update([
            'accomplished' => $accomplished,
            'accomplished_at' => $accomplished ? now() : null,
            'accomplished_by_id' => $accomplished ? $user->id : null,
            'remarks' => $remarks !== null && trim($remarks) !== '' ? trim($remarks) : null,
        ]);

        return $period->fresh();
    }

    // ── Signatures ──────────────────────────────────────────────────────────────

    private function sign(WorkSubstitutionPlan $plan, User $user, string $stage): void
    {
        $this->signatures->sign(
            $user,
            WorkSubstitutionPlan::class,
            $plan->id,
            "Work Substitution Plan #{$plan->id}",
            $this->contentFor($plan),
            ['stage' => $stage],
        );
    }

    /** Fields the signatures cover — the substitute's after-class columns are deliberately not part of it. */
    private function contentFor(WorkSubstitutionPlan $plan): string
    {
        return json_encode([
            'teacher' => $plan->teacher_id,
            'reason' => $plan->reason,
            'periods' => $plan->periods()->get()->map(fn ($p) => [
                $p->date->toDateString(), $p->class_schedule_id, $p->section_label, $p->room_label,
                $p->start_time, $p->end_time, $p->substitute_user_id, $p->activities, $p->expected_output,
            ])->all(),
        ]);
    }

    /**
     * Latest signature per stage: ['prepared' => [...], 'approved' => [...]], each with the signature
     * image, signer name/position and signing time.
     *
     * @return array<string,array{uri:?string,name:string,position:string,signed_at:mixed,sig:DigitalSignature}>
     */
    public function signaturesFor(WorkSubstitutionPlan $plan): array
    {
        $out = [];
        $sigs = DigitalSignature::with('signer')
            ->where('signable_type', WorkSubstitutionPlan::class)->where('signable_id', $plan->id)
            ->orderBy('signed_at')->get();

        foreach ($sigs as $sig) {
            $stage = $sig->metadata['stage'] ?? null;
            if (! $stage || ! $sig->signer) {
                continue;
            }
            $out[$stage] = [
                'uri' => $this->signatures->getSignatureDataUri($sig->signer),
                'name' => $sig->signer->name,
                'position' => (string) $sig->signer->position,
                'signed_at' => $sig->signed_at,
                'sig' => $sig,
            ];
        }

        return $out;
    }

    // ── Helpers ─────────────────────────────────────────────────────────────────

    public function label(WorkSubstitutionPlan $plan): string
    {
        $plan->loadMissing('teacher:id,name');

        return "Work Substitution Plan — {$plan->teacher->name}";
    }

    /** @return array<int,array<string,mixed>> */
    private function periodRows(WorkSubstitutionPlan $plan): array
    {
        return $plan->periods->map(fn (WorkSubstitutionPlanPeriod $p) => [
            'date' => $p->date->toDateString(),
            'class_schedule_id' => $p->class_schedule_id,
            'alp_program_cycle_id' => $p->alp_program_cycle_id,
            'start_time' => $this->hms($p->start_time),
            'end_time' => $this->hms($p->end_time),
            'substitute_user_id' => $p->substitute_user_id,
        ])->all();
    }

    private function hms(string $time): string
    {
        return strlen($time) === 5 ? $time.':00' : $time;
    }
}

<?php

namespace App\Services\ClassRecord;

use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\ClassRecordQuarter;
use App\Models\ClassRecord\ClassRecordQuarterApproval as Approval;
use App\Models\ClassRecord\SchoolYearQuarter;
use App\Models\User;
use App\Services\DigitalSignatureService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class QuarterApprovalService
{
    public const STAGE_TEACHER = 'teacher_submission';
    public const STAGE_AUH = 'auh_check';
    public const STAGE_ACIDAA = 'acidaa_check';
    public const STAGE_CID = 'cid_chief_check';

    public function __construct(
        private readonly DigitalSignatureService $signatures,
        private readonly ClassRecordSignoffService $resolver,
        private readonly QuarterApprovalNotifier $notifier,
    ) {}

    public function isAdmin(User $user): bool
    {
        return $user->hasPermission('class-records.admin');
    }

    /** @return array{auh_user_id: ?int, acidaa_user_id: ?int} */
    public function resolveRoute(ClassRecord $record): array
    {
        $auh = $this->resolver->auhApprover($record);
        $acidaa = $this->resolver->acidaaFor($record);
        $needsAcidaa = ! $this->resolver->auhIsAcidaa($record)
            && $acidaa !== null
            && (! $auh || (int) $auh->id !== (int) $acidaa->id);

        return [
            'auh_user_id' => $auh?->id,
            'acidaa_user_id' => $needsAcidaa ? $acidaa->id : null,
        ];
    }

    public function firstStatus(array $route): string
    {
        return Approval::STATUS_AWAITING_AUH;   // an unassigned AUH stage stays visible to admin/CID
    }

    public function submitOpensOn(ClassRecord $record, int $quarter): ?Carbon
    {
        $row = SchoolYearQuarter::where('school_year_id', $record->school_year_id)
            ->where('quarter', $quarter)->first();

        return $row?->end_date ? Carbon::parse($row->end_date)->startOfDay() : null;
    }

    /** sha256 input for ONE quarter: its assessments' max scores and every active student's scores. */
    public function contentHash(ClassRecord $record, int $quarter): string
    {
        $q = ClassRecordQuarter::where('class_record_id', $record->id)->where('quarter', $quarter)
            ->with(['assessments', 'students.scores'])->first();
        $payload = [
            'record' => $record->id,
            'quarter' => $quarter,
            'assessments' => $q ? $q->assessments->sortBy('id')->map(fn ($a) => [$a->id, (float) $a->max_score])->values()->all() : [],
            'scores' => $q ? $q->students->sortBy('id')->map(fn ($s) => [
                $s->id,
                $s->scores->sortBy('class_record_assessment_id')
                    ->map(fn ($sc) => [$sc->class_record_assessment_id, $sc->score === null ? null : (float) $sc->score])
                    ->values()->all(),
            ])->values()->all() : [],
        ];

        return hash('sha256', json_encode($payload));
    }

    public function submit(ClassRecord $record, int $quarter, User $user, ?string $pin): Approval
    {
        abort_unless($quarter >= 1 && $quarter <= 4, 422, 'Invalid quarter.');
        abort_unless(in_array((int) $user->id, $record->allTeacherIds(), true) || $this->isAdmin($user), 403, 'Only a teacher on this record can submit a quarter.');
        abort_unless($record->isCurrentSchoolYear(), 403, 'This class record is from a past school year and is read-only.');

        $opens = $this->submitOpensOn($record, $quarter);
        if ($opens && now()->startOfDay()->lt($opens)) {
            abort(422, "Quarter {$quarter} can be submitted from {$opens->format('F j, Y')}.");
        }

        $this->signatures->assertSigningPin($user, $pin);

        $approval = DB::transaction(function () use ($record, $quarter, $user) {
            $row = ClassRecordQuarter::firstOrCreate(
                ['class_record_id' => $record->id, 'quarter' => $quarter],
                ['is_locked' => false],
            );
            $locked = ClassRecordQuarter::whereKey($row->id)->lockForUpdate()->first();
            abort_if($locked->is_locked, 422, "Quarter {$quarter} is already submitted or locked.");
            abort_if(Approval::where('class_record_id', $record->id)->where('quarter', $quarter)->open()->exists(), 422, 'An approval is already open for this quarter.');

            $route = $this->resolveRoute($record);
            $cycle = 1 + (int) Approval::where('class_record_id', $record->id)->where('quarter', $quarter)
                ->where('type', Approval::TYPE_SUBMISSION)->max('cycle');

            $approval = Approval::create([
                'class_record_id' => $record->id,
                'class_record_quarter_id' => $locked->id,
                'quarter' => $quarter,
                'type' => Approval::TYPE_SUBMISSION,
                'cycle' => $cycle,
                'status' => $this->firstStatus($route),
                'requested_by_id' => $user->id,
                'requested_at' => now(),
                'auh_user_id' => $route['auh_user_id'],
                'acidaa_user_id' => $route['acidaa_user_id'],
                'content_hash' => $this->contentHash($record, $quarter),
            ]);
            $locked->update(['is_locked' => true, 'locked_at' => now()]);

            return $approval;
        });

        $this->sign($approval, $user, self::STAGE_TEACHER);
        $this->syncRecordStatus($record);
        $this->notifier->handoff($approval);

        return $approval;
    }

    public function latestSubmission(ClassRecord $record, int $quarter): ?Approval
    {
        return Approval::where('class_record_id', $record->id)->where('quarter', $quarter)
            ->where('type', Approval::TYPE_SUBMISSION)->orderByDesc('cycle')->first();
    }

    private function designated(Approval $a, User $user, string $stage): bool
    {
        return match ($stage) {
            'auh' => (int) $a->auh_user_id === (int) $user->id,
            'acidaa' => (int) $a->acidaa_user_id === (int) $user->id,
            'cid' => $user->hasRole('CID Chief'),
        };
    }

    /** @return 'auh'|'acidaa'|'cid'|null the stage $user may act on right now */
    public function actingStage(Approval $a, User $user): ?string
    {
        $admin = $this->isAdmin($user);
        if (! $admin && in_array((int) $user->id, $a->classRecord->allTeacherIds(), true)) {
            return null;
        }
        $stage = match ($a->status) {
            Approval::STATUS_AWAITING_AUH => 'auh',
            Approval::STATUS_AWAITING_ACIDAA => 'acidaa',
            Approval::STATUS_AWAITING_CID => 'cid',
            default => null,
        };
        if ($stage === null) {
            return null;
        }
        if ($admin) {
            return $stage;
        }
        // never two signatures from one person in one cycle
        if ((int) $a->auh_by_id === (int) $user->id || (int) $a->acidaa_by_id === (int) $user->id) {
            return null;
        }

        return $this->designated($a, $user, $stage) ? $stage : null;
    }

    /** Atomic compare-and-set on status; a racing or stale caller gets 409 (same contract as ClassRecordSignoffService::transition). */
    private function cas(Approval $a, string $from, array $set): void
    {
        $n = Approval::whereKey($a->id)->where('status', $from)->update($set);
        abort_if($n !== 1, 409, 'This approval was just updated by someone else. Refresh the page.');
        $a->forceFill($set)->syncOriginal();
    }

    private function setLock(ClassRecord $record, int $quarter, bool $locked): void
    {
        ClassRecordQuarter::where('class_record_id', $record->id)->where('quarter', $quarter)
            ->update(['is_locked' => $locked, 'locked_at' => $locked ? now() : null]);
    }

    public function approve(Approval $a, User $user, ?string $pin): void
    {
        $stage = $this->actingStage($a, $user);
        abort_if($stage === null, 403, 'You cannot act on this approval at its current stage.');
        $this->signatures->assertSigningPin($user, $pin);

        $from = $a->status;
        $actingAsAdmin = $this->isAdmin($user) && ! $this->designated($a, $user, $stage);
        [$set, $sigStage] = match ($stage) {
            'auh' => [['auh_by_id' => $user->id, 'auh_at' => now(),
                'status' => $a->acidaa_user_id ? Approval::STATUS_AWAITING_ACIDAA : Approval::STATUS_AWAITING_CID], self::STAGE_AUH],
            'acidaa' => [['acidaa_by_id' => $user->id, 'acidaa_at' => now(), 'status' => Approval::STATUS_AWAITING_CID], self::STAGE_ACIDAA],
            'cid' => [['cid_by_id' => $user->id, 'cid_at' => now(), 'status' => Approval::STATUS_APPROVED], self::STAGE_CID],
        };
        if ($actingAsAdmin) {
            $set['acting_as'] = 'admin';
        }

        $this->cas($a, $from, $set);
        $this->sign($a, $user, $sigStage, $actingAsAdmin ? ['acting_as' => 'admin'] : []);

        if ($a->status === Approval::STATUS_APPROVED) {
            $this->finalize($a);
        } else {
            $this->notifier->handoff($a);
        }
    }

    /** Final CID approval. Submission: the quarter stays locked. Unlock: the cascade reopens. */
    private function finalize(Approval $a): void
    {
        if ($a->type === Approval::TYPE_UNLOCK) {
            $this->applyUnlock($a->classRecord, $a->cascade_quarters ?: [$a->quarter], $a->quarter);
            $this->notifier->unlockDecided($a);

            return;
        }
        $this->syncRecordStatus($a->classRecord);
        $this->notifier->approved($a);
    }

    public function returnToTeacher(Approval $a, User $user, string $reason): void
    {
        abort_if(trim($reason) === '', 422, 'A reason is required to return this to the teacher.');
        abort_if($this->actingStage($a, $user) === null, 403, 'You cannot return this approval.');

        $this->cas($a, $a->status, ['status' => Approval::STATUS_RETURNED, 'reason' => trim($reason)]);
        if ($a->type === Approval::TYPE_SUBMISSION) {
            $this->setLock($a->classRecord, $a->quarter, false);
        }
        $this->syncRecordStatus($a->classRecord);
        $a->type === Approval::TYPE_UNLOCK
            ? $this->notifier->unlockDecided($a)
            : $this->notifier->returned($a, $user);
    }

    public function cancel(Approval $a, User $user): void
    {
        $isRequester = (int) $a->requested_by_id === (int) $user->id || $this->isAdmin($user);
        abort_unless($isRequester, 403, 'Only the person who filed this can withdraw it.');
        abort_unless($a->status === Approval::STATUS_AWAITING_AUH && $a->auh_by_id === null, 422, 'It can no longer be withdrawn — an approver has already acted.');

        $this->cas($a, Approval::STATUS_AWAITING_AUH, ['status' => Approval::STATUS_CANCELLED]);
        if ($a->type === Approval::TYPE_SUBMISSION) {
            $this->setLock($a->classRecord, $a->quarter, false);
        }
        $this->syncRecordStatus($a->classRecord);
    }

    /** Unlock rows are unique per (record, quarter, cycle); a declined or repeated request takes the next free number. */
    private function unlockCycle(ClassRecord $record, int $quarter): int
    {
        $cycle = (int) (Approval::where('class_record_id', $record->id)->where('quarter', $quarter)
            ->where('type', Approval::TYPE_SUBMISSION)->max('cycle') ?: 1);
        while (Approval::where('class_record_id', $record->id)->where('quarter', $quarter)
            ->where('type', Approval::TYPE_UNLOCK)->where('cycle', $cycle)->exists()) {
            $cycle++;
        }

        return $cycle;
    }

    /** @return int[] the quarter itself plus every later quarter that is currently locked */
    private function cascadeFor(ClassRecord $record, int $quarter): array
    {
        return array_merge([$quarter], ClassRecordQuarter::where('class_record_id', $record->id)
            ->where('quarter', '>', $quarter)->where('is_locked', true)->orderBy('quarter')
            ->pluck('quarter')->map(fn ($q) => (int) $q)->all());
    }

    public function requestUnlock(ClassRecord $record, int $quarter, User $user, string $reason, ?string $pin): Approval
    {
        abort_unless(in_array((int) $user->id, $record->allTeacherIds(), true) || $this->isAdmin($user), 403, 'Only a teacher on this record can request an unlock.');
        abort_unless($record->isCurrentSchoolYear(), 403, 'This class record is from a past school year and is read-only.');
        abort_if(trim($reason) === '', 422, 'Please give the reason for unlocking.');

        $latest = $this->latestSubmission($record, $quarter);
        abort_unless($latest && $latest->status === Approval::STATUS_APPROVED, 422, 'Only an approved quarter can be unlocked.');
        abort_if(Approval::where('class_record_id', $record->id)->where('quarter', $quarter)->open()->exists(), 422, 'An approval is already open for this quarter.');

        $this->signatures->assertSigningPin($user, $pin);

        $route = $this->resolveRoute($record);
        $row = Approval::create([
            'class_record_id' => $record->id,
            'class_record_quarter_id' => $latest->class_record_quarter_id,
            'quarter' => $quarter,
            'type' => Approval::TYPE_UNLOCK,
            'cycle' => $this->unlockCycle($record, $quarter),
            'status' => $this->firstStatus($route),
            'requested_by_id' => $user->id,
            'requested_at' => now(),
            'reason' => trim($reason),
            'auh_user_id' => $route['auh_user_id'],
            'acidaa_user_id' => $route['acidaa_user_id'],
            'cascade_quarters' => $this->cascadeFor($record, $quarter),
            'content_hash' => $this->contentHash($record, $quarter),
        ]);

        $this->sign($row, $user, self::STAGE_TEACHER);
        $this->notifier->handoff($row);

        return $row;
    }

    /** Reopen the listed quarters; any in-review submission in them is cancelled. */
    private function applyUnlock(ClassRecord $record, array $quarters, int $origin): void
    {
        foreach ($quarters as $q) {
            Approval::where('class_record_id', $record->id)->where('quarter', $q)
                ->where('type', Approval::TYPE_SUBMISSION)->open()
                ->update(['status' => Approval::STATUS_CANCELLED, 'reason' => "Reopened by an unlock of Q{$origin}"]);
            $this->setLock($record, (int) $q, false);
        }
        $this->syncRecordStatus($record);
    }

    public function emergencyUnlock(ClassRecord $record, int $quarter, User $admin, string $reason, ?string $pin): Approval
    {
        abort_unless($this->isAdmin($admin), 403, 'Only an administrator can force an unlock.');
        abort_unless($record->isCurrentSchoolYear(), 403, 'This class record is from a past school year and is read-only.');
        abort_if(trim($reason) === '', 422, 'A reason is required for an emergency unlock.');
        $q = ClassRecordQuarter::where('class_record_id', $record->id)->where('quarter', $quarter)->first();
        abort_unless($q && $q->is_locked, 422, 'This quarter is not locked.');
        $this->signatures->assertSigningPin($admin, $pin);

        $cascade = $this->cascadeFor($record, $quarter);
        $row = Approval::create([
            'class_record_id' => $record->id, 'class_record_quarter_id' => $q->id, 'quarter' => $quarter,
            'type' => Approval::TYPE_UNLOCK, 'cycle' => $this->unlockCycle($record, $quarter), 'status' => Approval::STATUS_APPROVED,
            'requested_by_id' => $admin->id, 'requested_at' => now(), 'reason' => trim($reason),
            'cid_by_id' => $admin->id, 'cid_at' => now(), 'acting_as' => 'admin',
            'cascade_quarters' => $cascade, 'content_hash' => $this->contentHash($record, $quarter),
        ]);
        $this->sign($row, $admin, self::STAGE_CID, ['acting_as' => 'admin', 'emergency' => true]);
        $this->applyUnlock($record, $cascade, $quarter);
        $this->notifier->unlockDecided($row);

        return $row;
    }

    public function reassign(Approval $a, string $stage, User $newApprover, User $admin): void
    {
        abort_unless($this->isAdmin($admin), 403, 'Only an administrator can reassign an approver.');
        abort_unless($a->isOpen(), 422, 'This approval is no longer open.');
        abort_unless(in_array($stage, ['auh', 'acidaa'], true), 422, 'Invalid stage.');
        $a->update($stage === 'auh' ? ['auh_user_id' => $newApprover->id] : ['acidaa_user_id' => $newApprover->id]);
        logger()->info('Class record approval reassigned', ['approval_id' => $a->id, 'stage' => $stage, 'to' => $newApprover->id, 'by' => $admin->id]);
        $this->notifier->handoff($a->fresh());
    }

    /** Signing failure is logged and never blocks (same contract as ClassRecordSignoffService::sign()). */
    private function sign(Approval $a, User $user, string $stage, array $extra = []): void
    {
        try {
            $record = $a->classRecord;
            $this->signatures->sign(
                signer: $user,
                signableType: Approval::class,
                signableId: $a->id,
                documentTitle: "Class Record — {$record->subject_name} — {$record->year_level_section} — Q{$a->quarter}",
                contentToHash: $a->content_hash ?? $this->contentHash($record, $a->quarter),
                metadata: array_merge(['stage' => $stage, 'quarter' => $a->quarter, 'cycle' => $a->cycle, 'type' => $a->type], $extra),
            );
        } catch (\Throwable $e) {
            logger()->error('Class record quarter sign failed', ['approval_id' => $a->id, 'stage' => $stage, 'error' => $e->getMessage()]);
        }
    }

    public function syncRecordStatus(ClassRecord $record): void
    {
        $fresh = ClassRecord::find($record->id);
        if (! $fresh || $fresh->status === 'archived') {
            return;
        }
        $rows = Approval::where('class_record_id', $fresh->id)->where('type', Approval::TYPE_SUBMISSION)->get();
        $locked = ClassRecordQuarter::where('class_record_id', $fresh->id)->where('is_locked', true)->pluck('quarter')->all();
        $approved = $rows->groupBy('quarter')
            ->filter(fn ($g) => $g->sortByDesc('cycle')->first()->status === Approval::STATUS_APPROVED)
            ->keys()->intersect($locked)->count();
        $status = $approved >= 4 ? 'checked' : ($rows->contains(fn ($r) => $r->isOpen()) ? 'submitted' : 'draft');
        ClassRecord::whereKey($fresh->id)->update(['status' => $status]);
        $record->status = $status;
    }
}

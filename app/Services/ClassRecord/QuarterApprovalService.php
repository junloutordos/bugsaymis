<?php

namespace App\Services\ClassRecord;

use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\ClassRecordQuarter;
use App\Models\ClassRecord\ClassRecordQuarterApproval as Approval;
use App\Models\ClassRecord\SchoolYearQuarter;
use App\Models\User;
use App\Services\DigitalSignatureService;
use App\Services\Rbac\DelegationService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class QuarterApprovalService
{
    public const STAGE_TEACHER = 'teacher_submission';
    public const STAGE_COSIGN = 'teacher_cosign';
    public const STAGE_AUH = 'auh_check';
    public const STAGE_ACIDAA = 'acidaa_check';
    public const STAGE_CID = 'cid_chief_check';

    public function __construct(
        private readonly DigitalSignatureService $signatures,
        private readonly ClassRecordSignoffService $resolver,
        private readonly QuarterApprovalNotifier $notifier,
        private readonly CharacterRatingService $characterRatings,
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

    /** The teacher on $record that $user is covering (Access Control → Delegations), if they only cover and don't teach it. */
    private function coveredTeacher(ClassRecord $record, User $user): ?User
    {
        return app(DelegationService::class)->onBehalfOf($user, $record->allTeacherIds(), 'class_records');
    }

    /** A teacher on the record — or someone currently covering one of them. */
    private function isTeacherOrCover(ClassRecord $record, User $user): bool
    {
        return in_array((int) $user->id, $record->allTeacherIds(), true) || $this->coveredTeacher($record, $user) !== null;
    }

    /** Signature metadata marking "signed for <covered teacher>" (empty for a teacher signing their own work). */
    private function behalfMeta(ClassRecord $record, User $user): array
    {
        return app(DelegationService::class)->signatureMeta($this->coveredTeacher($record, $user), 'class_records');
    }

    public function submit(ClassRecord $record, int $quarter, User $user, ?string $pin): Approval
    {
        abort_unless($quarter >= 1 && $quarter <= 4, 422, 'Invalid quarter.');
        abort_unless($this->isTeacherOrCover($record, $user) || $user->isSuperAdmin(), 403, 'Only a teacher on this record can submit a quarter.');
        abort_unless($record->isCurrentSchoolYear(), 403, 'This class record is from a past school year and is read-only.');

        $opens = $this->submitOpensOn($record, $quarter);
        if ($opens && now()->startOfDay()->lt($opens)) {
            abort(422, "Quarter {$quarter} can be submitted from {$opens->format('F j, Y')}.");
        }

        // CIM 4.6 §3.4.2.3 — character ratings are submitted together with the grade sheet. Hard gate:
        // every teacher on the record must have marked their Character Rating complete.
        if (! $user->isSuperAdmin()) {
            $missing = $this->characterRatings->missingRaters($record, $quarter);
            abort_if($missing !== [], 422, 'Character Rating is not complete for Quarter '.$quarter.'. Still pending: '.implode(', ', $missing).'. Open the Character Rating tab and mark it complete before submitting.');
        }

        $this->signatures->assertSigningPin($user, $pin);

        $approval = DB::transaction(function () use ($record, $quarter, $user) {
            $row = ClassRecordQuarter::firstOrCreate(
                ['class_record_id' => $record->id, 'quarter' => $quarter],
                ['is_locked' => false],
            );
            $locked = ClassRecordQuarter::whereKey($row->id)->lockForUpdate()->first();
            // A lock with no approval behind it is a leftover of the old Lock button: it may be submitted.
            abort_if($locked->is_locked && $this->hasStandingSubmission($record, $quarter), 422, "Quarter {$quarter} is already submitted or locked.");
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

        $this->sign($approval, $user, self::STAGE_TEACHER, $this->behalfMeta($record, $user));
        $this->syncRecordStatus($record);
        $this->notifier->handoff($approval);

        return $approval;
    }

    /**
     * A co-teacher on a shared record (e.g. PEHM) adds their own PIN signature to a standing submission,
     * so every teacher prints as a signed "Prepared by". The submitter already signed at submit.
     */
    public function coSign(ClassRecord $record, int $quarter, User $user, ?string $pin): Approval
    {
        abort_unless($this->isTeacherOrCover($record, $user), 403, 'Only a teacher on this record can co-sign.');
        abort_unless($record->isCurrentSchoolYear(), 403, 'This class record is from a past school year and is read-only.');

        $sub = $this->latestSubmission($record, $quarter);
        $quarterRow = ClassRecordQuarter::where('class_record_id', $record->id)->where('quarter', $quarter)->first();
        abort_unless(
            $sub !== null && ($sub->isOpen() || $sub->status === Approval::STATUS_APPROVED) && $quarterRow?->is_locked,
            422,
            "Quarter {$quarter} has no submission to co-sign.",
        );
        abort_if($this->hasTeacherSigned($sub, $user), 422, 'You have already signed this submission.');
        $covered = $this->coveredTeacher($record, $user);
        if ($covered && $this->hasTeacherSigned($sub, $covered)) {
            abort(422, "{$covered->name} has already signed this submission.");
        }

        $this->signatures->assertSigningPin($user, $pin);
        $this->sign($sub, $user, self::STAGE_COSIGN, $this->behalfMeta($record, $user));

        return $sub;
    }

    /** Has $user already signed this submission as a teacher (submitter or co-signer)? */
    public function hasTeacherSigned(Approval $a, User $user): bool
    {
        return \App\Models\DigitalSignature::where('signable_type', Approval::class)
            ->where('signable_id', $a->id)->where('signer_id', $user->id)
            ->get()
            ->contains(fn ($s) => in_array($s->metadata['stage'] ?? null, [self::STAGE_TEACHER, self::STAGE_COSIGN], true));
    }

    /** The quarter's latest submission is in review or approved (so its lock means something). */
    private function hasStandingSubmission(ClassRecord $record, int $quarter): bool
    {
        $sub = $this->latestSubmission($record, $quarter);

        return $sub !== null && ($sub->isOpen() || $sub->status === Approval::STATUS_APPROVED);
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

    /**
     * @return 'auh'|'acidaa'|'cid'|null the stage $user may act on right now.
     *
     * Only the stage's designated person (AUH/ACIDAA snapshotted at submit, CID Chief by role) or the
     * Administrator role may sign it. `class-records.admin` is NOT enough: the CID Chief holds it, and
     * must not be able to sign the unit-head or ACIDAA stage, a record they teach, or a second stage.
     */
    public function actingStage(Approval $a, User $user): ?string
    {
        $super = $user->isSuperAdmin();
        if (! $super && $this->isTeacherOrCover($a->classRecord, $user)) {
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
        if ($super) {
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

    public function approve(Approval $a, User $user, ?string $pin, ?User $authority = null): void
    {
        $authority ??= $user;   // who holds the stage: the covered approver under a delegation
        $stage = $this->actingStage($a, $authority);
        abort_if($stage === null, 403, 'You cannot act on this approval at its current stage.');
        $this->signatures->assertSigningPin($user, $pin);

        $from = $a->status;
        $actingAsAdmin = $user->isSuperAdmin() && ! $this->designated($a, $authority, $stage);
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
            // Quarters locked since the request was filed (e.g. a later quarter approved meanwhile) reopen too.
            $cascade = collect($a->cascade_quarters ?: [$a->quarter])->merge($this->cascadeFor($a->classRecord, $a->quarter))->unique()->sort()->values()->all();
            $this->applyUnlock($a->classRecord, $cascade, $a->quarter);
            $this->notifier->unlockDecided($a);

            return;
        }
        $this->syncRecordStatus($a->classRecord);
        $this->notifier->approved($a);
    }

    public function returnToTeacher(Approval $a, User $user, string $reason, ?User $authority = null): void
    {
        $authority ??= $user;   // who holds the stage: the covered approver under a delegation
        abort_if(trim($reason) === '', 422, 'A reason is required to return this to the teacher.');
        abort_if($this->actingStage($a, $authority) === null, 403, 'You cannot return this approval.');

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
        $isRequester = (int) $a->requested_by_id === (int) $user->id || $user->isSuperAdmin();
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
        abort_unless($this->isTeacherOrCover($record, $user) || $user->isSuperAdmin(), 403, 'Only a teacher on this record can request an unlock.');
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

        $this->sign($row, $user, self::STAGE_TEACHER, $this->behalfMeta($record, $user));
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
            // An unlock request for a quarter that is being reopened anyway has nothing left to ask for.
            Approval::where('class_record_id', $record->id)->where('quarter', $q)
                ->where('type', Approval::TYPE_UNLOCK)->open()
                ->update(['status' => Approval::STATUS_CANCELLED, 'reason' => "Quarter reopened by an unlock of Q{$origin}"]);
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

    /** When the approval reached the stage it is waiting at (the latest signature, or the filing itself). */
    public function stageEnteredAt(Approval $a): \Illuminate\Support\Carbon
    {
        return collect([$a->requested_at, $a->auh_at, $a->acidaa_at])->filter()->max() ?? $a->created_at;
    }

    /** An open approval that has sat at its current stage for 5 days or more. */
    public function isOverdue(Approval $a): bool
    {
        return $a->isOpen() && $this->stageEnteredAt($a)->lte(now()->subDays(5));
    }

    /** An open approval whose current stage has nobody able to act on it (no approver, or they are inactive). */
    public function isStranded(Approval $a): bool
    {
        if (! $a->isOpen()) {
            return false;
        }
        if ($a->status === Approval::STATUS_AWAITING_CID) {
            return $this->resolver->cidChiefFor($a->classRecord) === null;
        }
        $approverId = $a->status === Approval::STATUS_AWAITING_AUH ? $a->auh_user_id : $a->acidaa_user_id;

        return ! $approverId || ! User::whereKey($approverId)->where('status', '<>', 'inactive')->exists();
    }

    /** @return string draft|awaiting_*|approved|returned|unlock_pending|reopened */
    private function deriveState(?Approval $latestSubmission, bool $unlockOpen, bool $locked): string
    {
        $sub = $latestSubmission;

        return match (true) {
            $unlockOpen => 'unlock_pending',
            $sub && $sub->isOpen() => $sub->status,
            $sub && $sub->status === Approval::STATUS_APPROVED && $locked => 'approved',
            $sub && $sub->status === Approval::STATUS_APPROVED => 'reopened',
            $sub && $sub->status === Approval::STATUS_RETURNED => 'returned',
            default => 'draft',
        };
    }

    /**
     * Quarter states for many records in two queries (the records list).
     *
     * @param  iterable<ClassRecord>  $records
     * @return array<int, array<int, string>> [recordId => [1 => state, 2 => state, 3 => state, 4 => state]]
     */
    public function stateMap(iterable $records): array
    {
        $ids = collect($records)->pluck('id')->all();
        $rows = Approval::whereIn('class_record_id', $ids)->get(['id', 'class_record_id', 'quarter', 'type', 'cycle', 'status'])
            ->groupBy('class_record_id');
        $locks = ClassRecordQuarter::whereIn('class_record_id', $ids)->get(['class_record_id', 'quarter', 'is_locked'])
            ->groupBy('class_record_id');

        $out = [];
        foreach ($ids as $id) {
            $mine = $rows->get($id, collect());
            $myLocks = $locks->get($id, collect())->keyBy('quarter');
            foreach ([1, 2, 3, 4] as $q) {
                $qRows = $mine->where('quarter', $q);
                $sub = $qRows->where('type', Approval::TYPE_SUBMISSION)->sortByDesc('cycle')->first();
                $unlockOpen = $qRows->where('type', Approval::TYPE_UNLOCK)->contains(fn ($r) => $r->isOpen());
                $out[$id][$q] = $this->deriveState($sub, $unlockOpen, (bool) ($myLocks[$q]->is_locked ?? false));
            }
        }

        return $out;
    }

    /**
     * What the records list badge shows. The stored record status only reaches `checked` after all four quarters
     * are approved, so a record with Q1 approved still reads "draft" there; this reports real progress instead.
     *
     * @param  array<int, string>  $states  quarter => state, as returned by stateMap()
     * @return array{key:string, label:string, tone:string, note:?string}
     */
    public function progressSummary(array $states, string $storedStatus = 'draft'): array
    {
        if ($storedStatus === 'archived') {
            return ['key' => 'archived', 'label' => 'Archived', 'tone' => 'amber', 'note' => null];
        }

        $in = fn (array $wanted) => collect($states)->filter(fn ($st) => in_array($st, $wanted, true))->keys()->sort()->values();
        $approved = $in(['approved']);
        $note = $approved->isNotEmpty() ? 'Q'.$this->quarterRange($approved).' approved' : null;

        if ($approved->count() === 4) {
            return ['key' => 'checked', 'label' => 'Checked ✓', 'tone' => 'green', 'note' => null];
        }
        foreach ([
            ['returned', ['returned'], 'Returned', 'red'],
            ['unlock', ['unlock_pending'], 'Unlock requested', 'amber'],
            ['in_review', ['awaiting_auh', 'awaiting_acidaa', 'awaiting_cid'], 'In review', 'blue'],
            ['reopened', ['reopened'], 'Reopened', 'indigo'],
        ] as [$key, $wanted, $label, $tone]) {
            $hit = $in($wanted);
            if ($hit->isNotEmpty()) {
                return ['key' => $key, 'label' => 'Q'.$this->quarterRange($hit)." {$label}", 'tone' => $tone, 'note' => $note];
            }
        }
        if ($approved->isNotEmpty()) {
            return ['key' => 'approved', 'label' => 'Q'.$this->quarterRange($approved).' Approved', 'tone' => 'green', 'note' => null];
        }

        return ['key' => 'draft', 'label' => 'Draft', 'tone' => 'slate', 'note' => null];
    }

    /** Quarter numbers for a label after a leading "Q": [1] → "1", [1,2] → "1–Q2", [1,3] → "1, Q3". */
    private function quarterRange(\Illuminate\Support\Collection $quarters): string
    {
        $list = $quarters->map(fn ($q) => (int) $q)->values();
        if ($list->count() > 1 && $list->last() - $list->first() === $list->count() - 1) {
            return $list->first().'–Q'.$list->last();
        }

        return $list->implode(', Q');
    }

    /** People an administrator may hand a stuck AUH/ACIDAA stage to: unit heads and the current ACIDAA. */
    private function reassignCandidates(ClassRecord $record): array
    {
        $ids = \App\Models\Office::whereNotNull('unit_head')->pluck('unit_head')->map(fn ($id) => (int) $id);
        if ($acidaa = $this->resolver->acidaaFor($record)) {
            $ids->push((int) $acidaa->id);
        }
        $teachers = $record->allTeacherIds();

        return User::whereIn('id', $ids->unique()->reject(fn ($id) => in_array($id, $teachers, true))->all())
            ->where('status', '<>', 'inactive')->orderBy('name')->get(['id', 'name'])
            ->map(fn ($u) => ['id' => $u->id, 'name' => $u->name])->values()->all();
    }

    /** Everything the record page needs about the four quarters, for the viewer. */
    public function panel(ClassRecord $record, User $user): array
    {
        $isTeacher = $this->isTeacherOrCover($record, $user) || $user->isSuperAdmin();
        $coveredTeacher = $this->coveredTeacher($record, $user);
        $quarters = ClassRecordQuarter::where('class_record_id', $record->id)->get()->keyBy('quarter');
        $rows = Approval::where('class_record_id', $record->id)
            ->with(['classRecord', 'requestedBy', 'auhUser', 'acidaaUser', 'auhBy', 'acidaaBy', 'cidBy'])
            ->orderBy('cycle')->get();
        $sigs = \App\Models\DigitalSignature::where('signable_type', Approval::class)
            ->whereIn('signable_id', $rows->pluck('id'))->get()->groupBy('signable_id');
        $out = [];
        $candidates = null;

        foreach ([1, 2, 3, 4] as $q) {
            $qRows = $rows->where('quarter', $q);
            $sub = $qRows->where('type', Approval::TYPE_SUBMISSION)->sortByDesc('cycle')->first();
            $unlock = $qRows->where('type', Approval::TYPE_UNLOCK)->sortByDesc('id')->first();
            $openUnlock = $unlock && $unlock->isOpen() ? $unlock : null;
            $locked = (bool) ($quarters[$q]->is_locked ?? false);
            $open = $qRows->first(fn ($r) => $r->isOpen());
            $opens = $this->submitOpensOn($record, $q);

            $state = $this->deriveState($sub, $openUnlock !== null, $locked);

            $blocked = match (true) {
                ! $isTeacher => 'Only the teacher can submit.',
                ! $record->isCurrentSchoolYear() => 'Past school year — read-only.',
                ($locked && $sub && ($sub->isOpen() || $sub->status === Approval::STATUS_APPROVED)) || $open !== null => 'Already submitted or locked.',
                $opens && now()->startOfDay()->lt($opens) => 'Opens on '.$opens->format('F j, Y').'.',
                default => null,
            };

            $reassignStage = ($open && $this->isAdmin($user)) ? match ($open->status) {
                Approval::STATUS_AWAITING_AUH => 'auh',
                Approval::STATUS_AWAITING_ACIDAA => 'acidaa',
                default => null,
            } : null;
            $show = $openUnlock ?? $open ?? $sub;
            $out[$q] = [
                'quarter' => $q,
                'state' => $state,
                'cycle' => $sub?->cycle,
                'is_locked' => $locked,
                'opens_on' => $opens?->toDateString(),
                'can_submit' => $blocked === null,
                'submit_blocked_reason' => $blocked,
                'can_cosign' => $this->canCosign($record, $user, $sub, $locked, $sigs),
                'can_request_unlock' => $isTeacher && $state === 'approved' && $open === null && $record->isCurrentSchoolYear(),
                'can_emergency_unlock' => $this->isAdmin($user) && $locked && $record->isCurrentSchoolYear(),
                'can_cancel' => $open !== null && $open->status === Approval::STATUS_AWAITING_AUH && $open->auh_by_id === null
                    && ((int) $open->requested_by_id === (int) $user->id || $user->isSuperAdmin()),
                'acting_stage' => $open ? $this->actingStage($open, $user) : null,
                'can_reassign' => $reassignStage !== null,
                'reassign_stage' => $reassignStage,
                'reassign_candidates' => $reassignStage ? ($candidates ??= $this->reassignCandidates($record)) : [],
                'open_approval_id' => $open?->id,
                'returned_reason' => $state === 'returned' ? $sub->reason : null,
                'unlock' => $openUnlock ? ['id' => $openUnlock->id, 'reason' => $openUnlock->reason, 'cascade' => $openUnlock->cascade_quarters ?? [], 'status' => $openUnlock->status] : null,
                'stats' => $this->quarterStats($record, $q),
                'timeline' => $show ? $this->timelineFromSigs($show, $sigs->get($show->id, collect())) : [],
                'history' => $qRows->sortByDesc('id')->values()->map(fn ($r) => [
                    'cycle' => $r->cycle, 'type' => $r->type, 'status' => $r->status,
                    'at' => ($r->cid_at ?? $r->requested_at)?->toISOString(), 'reason' => $r->reason,
                ])->all(),
            ];
        }

        return [
            'has_pin' => ! empty($user->signature_pin),
            'signature_uri' => $this->signatures->getSignatureDataUri($user),
            // Set when the viewer works on this record only as a cover: signing needs THEIR OWN PIN, shown "for" this teacher.
            'signing_for' => $coveredTeacher?->name,
            'quarters' => $out,
        ];
    }

    /** Co-teacher who has not yet signed the quarter's standing submission. */
    private function canCosign(ClassRecord $record, User $user, ?Approval $sub, bool $locked, $sigs): bool
    {
        if (! $sub || ! $locked || ! ($sub->isOpen() || $sub->status === Approval::STATUS_APPROVED)) {
            return false;
        }
        if (! $record->relationLoaded('coTeachers')) {
            $record->load('coTeachers');
        }
        if ($record->coTeachers->isEmpty() || ! $this->isTeacherOrCover($record, $user)) {
            return false;
        }

        // Nobody has signed for me yet — and, when covering a teacher, that teacher hasn't signed either.
        $signerIds = array_filter([(int) $user->id, (int) $this->coveredTeacher($record, $user)?->id]);

        return ! $sigs->get($sub->id, collect())->contains(
            fn ($s) => in_array((int) $s->signer_id, $signerIds, true)
                && in_array($s->metadata['stage'] ?? null, [self::STAGE_TEACHER, self::STAGE_COSIGN], true)
        );
    }

    /** Headcount and score-entry completeness for one quarter (graded assessments x active students). */
    public function quarterStats(ClassRecord $record, int $quarter): array
    {
        $empty = ['enrolled' => 0, 'assessments' => 0, 'expected_scores' => 0, 'entered_scores' => 0, 'completeness_pct' => null, 'character_pending' => []];
        $q = ClassRecordQuarter::where('class_record_id', $record->id)->where('quarter', $quarter)->first();
        if (! $q) {
            return $empty;
        }

        $studentIds = \App\Models\ClassRecord\ClassRecordStudent::where('class_record_quarter_id', $q->id)
            ->where('is_active', true)->pluck('id');
        $assessmentIds = \App\Models\ClassRecord\ClassRecordAssessment::where('class_record_quarter_id', $q->id)
            ->where('is_graded', true)->pluck('id');
        $expected = $studentIds->count() * $assessmentIds->count();
        $entered = $expected === 0 ? 0 : \App\Models\ClassRecord\ClassRecordScore::whereIn('class_record_assessment_id', $assessmentIds)
            ->whereIn('class_record_student_id', $studentIds)->whereNotNull('score')->count();

        return [
            'enrolled' => $studentIds->count(),
            'assessments' => $assessmentIds->count(),
            'expected_scores' => $expected,
            'entered_scores' => $entered,
            'completeness_pct' => $expected === 0 ? null : (int) round($entered / $expected * 100),
            'character_pending' => $this->characterRatings->missingRaters($record, $quarter),
        ];
    }

    /** Signer timeline for one approval (loads its own signatures). Used by the inbox. */
    public function timelineFor(Approval $a): array
    {
        $a->loadMissing(['classRecord', 'requestedBy', 'auhUser', 'acidaaUser', 'auhBy', 'acidaaBy', 'cidBy']);

        return $this->timelineFromSigs($a, \App\Models\DigitalSignature::where('signable_type', Approval::class)->where('signable_id', $a->id)->get());
    }

    private function timelineFromSigs(Approval $a, $sigs): array
    {
        $token = fn (string $stage) => optional($sigs->first(fn ($s) => ($s->metadata['stage'] ?? null) === $stage))->verification_token;
        $state = function (bool $required, $done, bool $isCurrent): string {
            if (! $required) {
                return 'skipped';
            }
            if ($done) {
                return 'done';
            }

            return $isCurrent ? 'current' : 'pending';
        };
        $cur = $a->status;
        $acidaaRequired = $a->acidaa_user_id !== null || $a->acidaa_at !== null;

        return [
            ['key' => 'teacher', 'label' => 'Submitted by', 'position' => 'Subject Teacher', 'name' => $a->requestedBy?->name,
                'at' => $a->requested_at?->toISOString(), 'state' => 'done', 'note' => null, 'verify_token' => $token(self::STAGE_TEACHER)],
            ['key' => 'auh', 'label' => 'Checked by', 'position' => $this->resolver->auhPosition($a->classRecord),
                'name' => ($a->auhBy ?? $a->auhUser)?->name, 'at' => $a->auh_at?->toISOString(),
                'state' => $state(true, $a->auh_at, $cur === Approval::STATUS_AWAITING_AUH),
                'note' => $a->auh_user_id ? null : 'No approver assigned', 'verify_token' => $token(self::STAGE_AUH)],
            ['key' => 'acidaa', 'label' => 'Checked by', 'position' => 'Assistant CID Chief for Academic Affairs',
                'name' => ($a->acidaaBy ?? $a->acidaaUser)?->name, 'at' => $a->acidaa_at?->toISOString(),
                'state' => $state($acidaaRequired, $a->acidaa_at, $cur === Approval::STATUS_AWAITING_ACIDAA),
                'note' => $acidaaRequired ? null : 'Not required', 'verify_token' => $token(self::STAGE_ACIDAA)],
            ['key' => 'cid', 'label' => 'Approved by', 'position' => 'Curriculum and Instruction Division Chief',
                'name' => ($a->cidBy ?? $this->resolver->cidChiefFor($a->classRecord))?->name, 'at' => $a->cid_at?->toISOString(),
                'state' => $state(true, $a->cid_at, $cur === Approval::STATUS_AWAITING_CID),
                'note' => null, 'verify_token' => $token(self::STAGE_CID)],
        ];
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

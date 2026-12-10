<?php

namespace App\Services\ClassRecord;

use App\Jobs\NotifyWatApprovedStudentsJob;
use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\WatReview;
use App\Models\ClassRecord\WatReviewComment;
use App\Models\DigitalSignature;
use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\Section;
use App\Models\User;
use App\Services\DigitalSignatureService;
use App\Services\PersonNameFormatter;
use App\Services\Rbac\DelegationService;
use App\Services\FacultyLoading\AdvisoryScheduleScopeService;
use Carbon\Carbon;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Weekly Assessment Tracker review chain, per section per week:
 *
 *   Homeroom Coordinator (comments → signs "reviewed", locks teachers)
 *     → ACIDAA (signs "reviewed") → CID Chief (signs "approved").
 *
 * ACIDAA / CID Chief may instead return it: it goes back to the coordinator in a new cycle and
 * teachers may edit again. Every stage verifies the signer's PIN BEFORE any state change, moves
 * state with an atomic compare-and-set (a double click or stale page gets a 409, never a second
 * signature), then writes a DigitalSignature over the week's content hash. Modeled on
 * QuarterApprovalService.
 *
 * Stage authority is by identity — the resolved Homeroom Coordinator (the person printed as
 * "Consolidated by"), the ACIDAA designation holder, the CID Chief role — plus the Administrator
 * role. class-records.admin is deliberately NOT enough: the CID Chief holds it and must not be
 * able to sign the coordinator or ACIDAA stage.
 */
class WatReviewService
{
    public const COORDINATOR = 'coordinator';
    public const ACIDAA = 'acidaa';
    public const CID = 'cid';

    public function __construct(
        private readonly DigitalSignatureService $signatures,
        private readonly ClassRecordSignoffService $signoff,
        private readonly AdvisoryScheduleScopeService $advisory,
        private readonly WatNotifier $notifier,
        private readonly PersonNameFormatter $names,
    ) {}

    // ── Lookups ───────────────────────────────────────────────────────────────

    public static function monday(string|Carbon $date): string
    {
        return WatLockService::monday($date);
    }

    public function find(int $sectionId, int $schoolYearId, string $weekStart): ?WatReview
    {
        return WatReview::where('section_id', $sectionId)
            ->where('school_year_id', $schoolYearId)
            ->where('week_start', self::monday($weekStart))
            ->first();
    }

    private function termId(int $schoolYearId): ?int
    {
        return AcademicTerm::where('school_year_id', $schoolYearId)->orderByDesc('is_current')->orderBy('id')->value('id');
    }

    /** The Homeroom Coordinator printed as "Consolidated by": grade-wide coordinator wins over a per-section adviser. */
    public function coordinatorFor(int $sectionId, int $schoolYearId): ?User
    {
        $termId = $this->termId($schoolYearId);
        $userId = $termId ? $this->advisory->adviserUserIdsBySection($termId, [$sectionId])->get($sectionId) : null;

        return $userId ? User::find($userId) : null;
    }

    public function acidaaFor(int $schoolYearId): ?User
    {
        return $this->signoff->acidaaForSchoolYear($schoolYearId);
    }

    public function cidChiefFor(int $schoolYearId): ?User
    {
        return $this->signoff->cidChiefForSchoolYear($schoolYearId);
    }

    /** May $user act as the coordinator stage for this section (before any row exists)? */
    public function canCoordinate(User $user, int $sectionId, int $schoolYearId): bool
    {
        if ($user->isSuperAdmin()) {
            return true;
        }

        $coordinatorId = (int) $this->coordinatorFor($sectionId, $schoolYearId)?->id;

        // The coordinator themselves, or whoever currently covers them (Access Control → Delegations).
        return $coordinatorId > 0 && in_array($coordinatorId, $user->actingIds('wat'), true);
    }

    /** Row for the section-week, created (idempotently) with the coordinator / ACIDAA snapshotted. */
    public function ensure(int $sectionId, int $schoolYearId, string $weekStart): WatReview
    {
        $keys = ['section_id' => $sectionId, 'school_year_id' => $schoolYearId, 'week_start' => self::monday($weekStart)];

        $review = WatReview::where($keys)->first();
        if (! $review) {
            try {
                $review = WatReview::create($keys + [
                    'status' => WatReview::STATUS_OPEN,
                    'cycle' => 1,
                    'coordinator_user_id' => $this->coordinatorFor($sectionId, $schoolYearId)?->id,
                    'acidaa_user_id' => $this->acidaaFor($schoolYearId)?->id,
                ]);
            } catch (UniqueConstraintViolationException) {
                $review = WatReview::where($keys)->firstOrFail();
            }
        }

        // Legacy single-stage rows and rows opened before anyone held a designation pick the holders up now.
        $fill = [];
        if (! $review->coordinator_user_id && ($c = $this->coordinatorFor($sectionId, $schoolYearId))) {
            $fill['coordinator_user_id'] = $c->id;
        }
        if (! $review->acidaa_user_id && ($a = $this->acidaaFor($schoolYearId))) {
            $fill['acidaa_user_id'] = $a->id;
        }
        if ($fill) {
            $review->forceFill($fill)->save();
        }

        return $review;
    }

    /** Unsaved stand-in for a section-week nobody has touched yet, so read models need no special case. */
    public function preview(int $sectionId, int $schoolYearId, string $weekStart): WatReview
    {
        return new WatReview([
            'section_id' => $sectionId, 'school_year_id' => $schoolYearId, 'week_start' => self::monday($weekStart),
            'status' => WatReview::STATUS_OPEN, 'cycle' => 1,
            'coordinator_user_id' => $this->coordinatorFor($sectionId, $schoolYearId)?->id,
            'acidaa_user_id' => $this->acidaaFor($schoolYearId)?->id,
        ]);
    }

    // ── Who may act ───────────────────────────────────────────────────────────

    /** @return 'coordinator'|'acidaa'|'cid'|null the stage $user may act on right now */
    public function actingStage(WatReview $r, User $user): ?string
    {
        $stage = match ($r->status) {
            WatReview::STATUS_OPEN, WatReview::STATUS_IN_REVIEW, WatReview::STATUS_LEGACY, WatReview::STATUS_AMENDED => self::COORDINATOR,
            WatReview::STATUS_COORDINATOR_REVIEWED => self::ACIDAA,
            WatReview::STATUS_ACIDAA_REVIEWED => self::CID,
            default => null,
        };
        if ($stage === null) {
            return null;
        }
        if ($user->isSuperAdmin()) {
            return $stage;
        }
        // never two signatures from one person in one cycle
        if ($stage !== self::COORDINATOR
            && in_array((int) $user->id, array_filter([(int) $r->coordinator_by_id, (int) $r->acidaa_by_id]), true)) {
            return null;
        }

        return $this->designated($r, $user, $stage) ? $stage : null;
    }

    /**
     * Is $user the person this stage belongs to? The Homeroom Coordinator stage also accepts someone who
     * currently covers the coordinator (Access Control → Delegations, module "wat") — they stay themselves
     * and sign with their own PIN. The ACIDAA and CID Chief stages are approver roles and are never delegated.
     */
    private function designated(WatReview $r, User $user, string $stage): bool
    {
        $coordinatorId = fn () => (int) ($r->coordinator_user_id ?: $this->coordinatorFor($r->section_id, $r->school_year_id)?->id);

        return match ($stage) {
            self::COORDINATOR => $coordinatorId() > 0 && in_array($coordinatorId(), $user->actingIds('wat'), true),
            self::ACIDAA => (int) $r->acidaa_user_id === (int) $user->id
                || (int) $this->acidaaFor($r->school_year_id)?->id === (int) $user->id,
            self::CID => $user->hasRole('CID Chief'),
        };
    }

    public function stageLabel(?string $stage): string
    {
        return match ($stage) {
            self::COORDINATOR => 'Homeroom Coordinator review',
            self::ACIDAA => 'ACIDAA review',
            self::CID => 'CID Chief approval',
            default => '—',
        };
    }

    // ── Content hash ──────────────────────────────────────────────────────────

    /** sha256 input: every plotted occurrence of the week (what the coordinator actually reviewed). */
    public function contentHash(int $sectionId, int $schoolYearId, string $weekStart): string
    {
        $week = WatRuleService::weekData($sectionId, $schoolYearId, self::monday($weekStart));
        $rows = collect($week['days'])->flatMap(fn ($day) => collect($day['items'])->map(fn ($i) => [
            (string) $i['id'], $i['date'], $i['title'], $i['assessment_type'] ?? null, (bool) $i['is_graded'], (bool) $i['is_major'],
        ]))->sortBy(fn ($row) => $row[1].'|'.$row[0])->values()->all();

        return hash('sha256', json_encode(['section' => $sectionId, 'week' => self::monday($weekStart), 'items' => $rows]));
    }

    // ── Teachers ──────────────────────────────────────────────────────────────

    /**
     * Teachers affected by this section-week: everyone on a class record in the homeroom, plus the
     * teachers of pooled Science Core / Elective records that have something plotted in the week.
     *
     * @return Collection<int, User>
     */
    public function teachers(int $sectionId, int $schoolYearId, string $weekStart): Collection
    {
        $monday = self::monday($weekStart);
        $grade = Section::where('id', $sectionId)->value('levelid');
        $pool = $grade !== null ? WatRuleService::poolSectionIds($sectionId, (int) $grade) : [$sectionId];

        $own = ClassRecord::with('coTeachers')->where('school_year_id', $schoolYearId)
            ->where('section_id', $sectionId)->where('status', '<>', 'archived')->get();

        $pooledIds = WatRuleService::assessmentOccurrencesQuery($schoolYearId)
            ->whereIn('cr.section_id', array_diff($pool, [$sectionId]))
            ->whereRaw(WatRuleService::OCCURRENCE_DATE_SQL.' BETWEEN ? AND ?', [$monday, Carbon::parse($monday)->addDays(6)->toDateString()])
            ->distinct()->pluck('cr.id');
        $pooled = $pooledIds->isEmpty() ? collect() : ClassRecord::with('coTeachers')->whereIn('id', $pooledIds)->get();

        $ids = $own->concat($pooled)->flatMap(fn (ClassRecord $r) => $r->allTeacherIds())->unique()->values();

        return User::whereIn('id', $ids)->where('status', '<>', 'inactive')->get();
    }

    // ── Coordinator: comment (opens the revision window) ──────────────────────

    public function comment(int $sectionId, int $schoolYearId, string $weekStart, User $user, string $body): WatReview
    {
        abort_unless($this->canCoordinate($user, $sectionId, $schoolYearId), 403, 'Only the Homeroom Coordinator of this section can comment on its WAT.');
        $body = trim($body);
        abort_if($body === '', 422, 'Write a comment for the teachers.');

        $review = $this->ensure($sectionId, $schoolYearId, $weekStart);
        abort_if($review->isLocked(), 409, 'This WAT is already reviewed and locked. It has to be returned before teachers can revise it.');

        DB::transaction(function () use ($review, $user, $body) {
            if ($review->status !== WatReview::STATUS_IN_REVIEW) {
                $review->forceFill(['status' => WatReview::STATUS_IN_REVIEW])->save();
            }
            WatReviewComment::create([
                'wat_review_id' => $review->id, 'author_id' => $user->id,
                'kind' => WatReviewComment::KIND_COMMENT, 'cycle' => $review->cycle, 'body' => $body,
            ]);
        });

        $this->notifier->revisionRequested($review, $user, $body, $this->teachers($sectionId, $schoolYearId, $weekStart));

        return $review->fresh();
    }

    // ── Coordinator: sign "reviewed" (locks teachers) ─────────────────────────

    public function coordinatorReview(int $sectionId, int $schoolYearId, string $weekStart, User $user, ?string $pin, ?string $remarks = null, bool $pinVerified = false): WatReview
    {
        abort_unless($this->canCoordinate($user, $sectionId, $schoolYearId), 403, 'Only the Homeroom Coordinator of this section can review its WAT.');
        $covered = app(DelegationService::class)->onBehalfOf($user, array_filter([(int) $this->coordinatorFor($sectionId, $schoolYearId)?->id]), 'wat');
        if (! $pinVerified) {
            $this->signatures->assertSigningPin($user, $pin);
        }

        $review = $this->ensure($sectionId, $schoolYearId, $weekStart);
        abort_if(! in_array($review->status, [WatReview::STATUS_OPEN, WatReview::STATUS_IN_REVIEW, WatReview::STATUS_LEGACY, WatReview::STATUS_AMENDED], true), 409, 'This WAT was just updated by someone else. Refresh the page.');

        // Same assessment, same day, every section the teacher handles for the subject. Administrators may override.
        if (! $user->hasPermission('class-records.admin')) {
            $gaps = app(WatSiblingParityService::class)->gaps($sectionId, $schoolYearId, $weekStart);
            abort_if($gaps !== [], 422, 'This week cannot be signed yet. A teacher\'s assessments must be the same in every section they handle — '.implode('; ', array_slice($gaps, 0, 5)).(count($gaps) > 5 ? '; and '.(count($gaps) - 5).' more' : '').'.');
        }

        $acting = $user->isSuperAdmin() && (int) $this->coordinatorFor($sectionId, $schoolYearId)?->id !== (int) $user->id;
        $acidaaId = (int) ($review->acidaa_user_id ?: 0);
        $needsAcidaa = $acidaaId > 0 && $acidaaId !== (int) $user->id;
        $set = [
            'status' => $needsAcidaa ? WatReview::STATUS_COORDINATOR_REVIEWED : WatReview::STATUS_ACIDAA_REVIEWED,
            'coordinator_by_id' => $user->id,
            'coordinator_at' => now(),
            'content_hash' => $this->contentHash($sectionId, $schoolYearId, $weekStart),
            'acting_as' => $acting ? 'admin' : null,
            'revision_pending_at' => null,
        ];

        $this->cas($review, $review->status, $set);
        app(WatRescheduleService::class)->markCovered($review);
        if (filled($remarks)) {
            WatReviewComment::create([
                'wat_review_id' => $review->id, 'author_id' => $user->id, 'kind' => WatReviewComment::KIND_NOTE,
                'cycle' => $review->cycle, 'body' => trim($remarks),
            ]);
        }
        $this->sign($review, $user, WatReview::STAGE_COORDINATOR, array_merge(
            $acting ? ['acting_as' => 'admin'] : [],
            app(DelegationService::class)->signatureMeta($covered, 'wat'),
        ));

        $this->notifier->coordinatorReviewed($review, $user, $this->teachers($sectionId, $schoolYearId, $weekStart));

        return $review;
    }

    // ── ACIDAA / CID Chief ────────────────────────────────────────────────────

    public function approve(WatReview $r, User $user, ?string $pin, bool $pinVerified = false, ?User $authority = null): WatReview
    {
        $authority ??= $user;   // who holds the stage: the covered approver under a delegation
        $stage = $this->actingStage($r, $authority);
        abort_if($stage === null || $stage === self::COORDINATOR, 403, 'You cannot act on this WAT at its current stage.');
        if (! $pinVerified) {
            $this->signatures->assertSigningPin($user, $pin);
        }

        abort_if($r->isRevisionPending(), 409, 'Assessments were rescheduled after the coordinator signed. The Homeroom Coordinator has to generate and sign the updated WAT first.');

        // What the later signers sign must be what the coordinator reviewed.
        abort_if(
            $r->content_hash && ! hash_equals($r->content_hash, $this->contentHash($r->section_id, $r->school_year_id, $r->week_start->toDateString())),
            409,
            'The plotted assessments for this week changed after the coordinator signed. Return it to the coordinator so it can be reviewed again.',
        );

        $from = $r->status;
        $acting = $user->isSuperAdmin() && ! $this->designated($r, $authority, $stage);
        [$set, $sigStage] = $stage === self::ACIDAA
            ? [['acidaa_by_id' => $user->id, 'acidaa_at' => now(), 'status' => WatReview::STATUS_ACIDAA_REVIEWED], WatReview::STAGE_ACIDAA]
            : [['cid_by_id' => $user->id, 'cid_at' => now(), 'status' => WatReview::STATUS_APPROVED], WatReview::STAGE_CID];
        if ($acting) {
            $set['acting_as'] = 'admin';
        }

        $this->cas($r, $from, $set);
        $this->sign($r, $user, $sigStage, $acting ? ['acting_as' => 'admin'] : []);

        if ($r->status === WatReview::STATUS_APPROVED) {
            $recipients = $this->teachers($r->section_id, $r->school_year_id, $r->week_start->toDateString())
                ->concat(array_filter([User::find($r->coordinator_by_id)]))
                ->unique('id');
            $this->notifier->approved($r, $recipients);
            $this->queueStudentSchedules($r);
            app(WatRescheduleService::class)->confirmStudentsFor($r);
        } else {
            $this->notifier->handoff($r);
        }

        return $r;
    }

    /**
     * Students get their week's schedule by email once the CID Chief has approved (see
     * NotifyWatApprovedStudentsJob for the Monday cutoff and once-per-cycle rule). A queue hiccup must
     * never undo or fail the signature that has already been recorded.
     */
    private function queueStudentSchedules(WatReview $r): void
    {
        try {
            NotifyWatApprovedStudentsJob::dispatch((int) $r->id, (int) $r->cycle);
        } catch (\Throwable $e) {
            logger()->error('WAT student email dispatch failed', ['wat_review_id' => $r->id, 'error' => $e->getMessage()]);
        }
    }

    /**
     * One PIN, many weeks. Each item is checked and signed on its own (own DigitalSignature record);
     * a stale, unauthorized or tampered item is skipped and reported, never blocks the others.
     *
     * @param  array<int>  $ids
     * @return array{approved: array<int, int>, skipped: array<int, array{id: int, reason: string}>}
     */
    public function bulkApprove(array $ids, User $user, ?string $pin): array
    {
        $this->signatures->assertSigningPin($user, $pin);

        $approved = [];
        $skipped = [];
        foreach (WatReview::whereIn('id', $ids)->orderBy('week_start')->orderBy('section_id')->get() as $review) {
            try {
                $this->approve($review, $user, $pin, true);
                $approved[] = $review->id;
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
                $skipped[] = ['id' => $review->id, 'reason' => $e->getMessage() ?: 'Could not be approved.'];
            }
        }

        return compact('approved', 'skipped');
    }

    /** ACIDAA / CID Chief send the week back to the coordinator; teachers may edit again; new cycle. */
    public function returnReview(WatReview $r, User $user, string $reason, ?User $authority = null): WatReview
    {
        $authority ??= $user;   // who holds the stage: the covered approver under a delegation
        $reason = trim($reason);
        abort_if($reason === '', 422, 'A reason is required to return this WAT.');
        $stage = $this->actingStage($r, $authority);
        abort_if($stage === null || $stage === self::COORDINATOR, 403, 'You cannot return this WAT.');

        $cycle = (int) $r->cycle;
        $this->cas($r, $r->status, [
            'status' => WatReview::STATUS_IN_REVIEW,
            'cycle' => $cycle + 1,
            'coordinator_by_id' => null, 'coordinator_at' => null,
            'acidaa_by_id' => null, 'acidaa_at' => null,
            'cid_by_id' => null, 'cid_at' => null,
            'content_hash' => null, 'acting_as' => null,
            'returned_by_id' => $user->id, 'returned_at' => now(), 'returned_reason' => $reason,
        ]);
        WatReviewComment::create([
            'wat_review_id' => $r->id, 'author_id' => $user->id, 'kind' => WatReviewComment::KIND_RETURN,
            'cycle' => $cycle, 'body' => $reason,
        ]);

        $recipients = $this->teachers($r->section_id, $r->school_year_id, $r->week_start->toDateString())
            ->concat(array_filter([$r->coordinatorUser]))
            ->unique('id');
        $this->notifier->returned($r, $user, $reason, $recipients);

        return $r;
    }

    // ── Coordinator: regenerate a signed week after accepted reschedules ──────

    /**
     * Moves a signed week (coordinator_reviewed / acidaa_reviewed / approved) with accepted reschedules into a
     * new cycle: signatures cleared, teachers stay locked, the coordinator signs the updated WAT afresh and it
     * goes through ACIDAA and the CID Chief again.
     */
    public function amend(WatReview $r, User $user): WatReview
    {
        abort_unless($this->canCoordinate($user, (int) $r->section_id, (int) $r->school_year_id), 403, 'Only the Homeroom Coordinator of this section can generate the updated WAT.');
        abort_if(! $r->isRevisionPending(), 409, 'There are no accepted reschedules waiting for an updated WAT.');
        abort_if(! in_array($r->status, [WatReview::STATUS_COORDINATOR_REVIEWED, WatReview::STATUS_ACIDAA_REVIEWED, WatReview::STATUS_APPROVED], true), 409, 'This WAT was just updated by someone else. Refresh the page.');

        $cycle = (int) $r->cycle;
        $this->cas($r, $r->status, [
            'status' => WatReview::STATUS_AMENDED,
            'cycle' => $cycle + 1,
            'revision_no' => (int) $r->revision_no + 1,
            'coordinator_by_id' => null, 'coordinator_at' => null,
            'acidaa_by_id' => null, 'acidaa_at' => null,
            'cid_by_id' => null, 'cid_at' => null,
            'content_hash' => null, 'acting_as' => null,
        ]);
        WatReviewComment::create([
            'wat_review_id' => $r->id, 'author_id' => $user->id, 'kind' => WatReviewComment::KIND_RESCHEDULE,
            'cycle' => $cycle + 1, 'body' => 'Updated WAT generated (Revision '.$r->revision_no.') after accepted reschedules. Awaiting the coordinator\'s new signature.',
        ]);

        return $r;
    }

    // ── Teacher corrections after the coordinator signed ──────────────────────

    /**
     * A teacher corrected the title / max score of assessments in a signed week (nothing else can change
     * there). No re-review: for every locking review covering the touched dates this writes an audit
     * note, refreshes the stored content hash of reviews still awaiting ACIDAA / CID Chief — so their
     * "changed after the coordinator signed" check keeps passing — and tells the people who signed or
     * must sign next. An already-approved review keeps the hash it was signed with.
     *
     * @param  array<int, array{id: int, dates: array<int, string>, title_from: string, title_to: string, max_from: float, max_to: float}>  $edits
     */
    public function recordPostReviewEdits(ClassRecord $record, array $edits, User $user): void
    {
        $lock = app(WatLockService::class);
        $perReview = [];
        foreach ($edits as $edit) {
            foreach ($edit['dates'] as $date) {
                foreach ($lock->lockingReviews($record->section_id, (int) $record->school_year_id, $date) as $review) {
                    $perReview[$review->id]['review'] = $review;
                    $perReview[$review->id]['edits'][$edit['id']] = $edit;
                }
            }
        }

        foreach ($perReview as $entry) {
            /** @var WatReview $review */
            $review = $entry['review'];
            $lines = collect($entry['edits'])->map(function (array $e) {
                $parts = [];
                if ($e['title_from'] !== $e['title_to']) {
                    $parts[] = 'title "'.$e['title_from'].'" → "'.$e['title_to'].'"';
                }
                if (abs($e['max_from'] - $e['max_to']) > 0.0001) {
                    $parts[] = 'max score '.(float) $e['max_from'].' → '.(float) $e['max_to'];
                }

                return implode('; ', $parts);
            })->filter()->values();
            if ($lines->isEmpty()) {
                continue;
            }

            $summary = $lines->implode(' | ');
            $body = "Post-review edit by {$user->name} ({$record->subject_name}): {$summary}";
            WatReviewComment::create([
                'wat_review_id' => $review->id, 'author_id' => $user->id,
                'kind' => WatReviewComment::KIND_NOTE, 'cycle' => $review->cycle, 'body' => mb_substr($body, 0, 2000),
            ]);

            if ($review->content_hash && in_array($review->status, WatReview::OPEN_STATUSES, true)) {
                WatReview::whereKey($review->id)->whereIn('status', WatReview::OPEN_STATUSES)->update([
                    'content_hash' => $this->contentHash($review->section_id, $review->school_year_id, $review->week_start->toDateString()),
                    'updated_at' => now(),
                ]);
            }

            $ids = array_filter([
                $review->coordinator_by_id ?: $review->coordinator_user_id,
                $review->status === WatReview::STATUS_APPROVED ? $review->acidaa_by_id : null,
                $review->status === WatReview::STATUS_APPROVED ? $review->cid_by_id : null,
            ]);
            $recipients = User::whereIn('id', $ids)->get()
                ->concat($this->notifier->nextApprovers($review))
                ->reject(fn (User $u) => (int) $u->id === (int) $user->id)
                ->unique('id');
            $this->notifier->editedAfterReview($review, $user, $record->subject_name.' — '.$summary, $recipients);
        }
    }

    /** Atomic compare-and-set on status; a racing or stale caller gets 409. */
    private function cas(WatReview $r, string $from, array $set): void
    {
        $n = WatReview::whereKey($r->id)->where('status', $from)->update($set + ['updated_at' => now()]);
        abort_if($n !== 1, 409, 'This WAT was just updated by someone else. Refresh the page.');
        $r->forceFill($set)->syncOriginal();
    }

    /** Signing failure is logged and never blocks the workflow (same contract as the class-record sign-off). */
    private function sign(WatReview $r, User $user, string $stage, array $extra = []): void
    {
        try {
            $section = Section::find($r->section_id, ['levelid', 'sectionname']);
            $this->signatures->sign(
                signer: $user,
                signableType: WatReview::class,
                signableId: $r->id,
                documentTitle: 'Weekly Assessment Tracker — Grade '.($section->levelid ?? '').' '.($section->sectionname ?? '').' — Week of '.$r->week_start->format('M d, Y'),
                contentToHash: $r->content_hash ?? $this->contentHash($r->section_id, $r->school_year_id, $r->week_start->toDateString()),
                metadata: array_merge(['stage' => $stage, 'cycle' => $r->cycle, 'section_id' => $r->section_id, 'week_start' => $r->week_start->toDateString()], $extra),
            );
        } catch (\Throwable $e) {
            logger()->error('WAT review sign failed', ['wat_review_id' => $r->id, 'stage' => $stage, 'error' => $e->getMessage()]);
        }
    }

    // ── Read models ───────────────────────────────────────────────────────────

    /**
     * Current-cycle signatures keyed by stage: ['uri' => signature image data URI, 'name', 'position',
     * 'signed_at', 'token'] — for the printed form and the verification link.
     */
    public function signaturesFor(?WatReview $r): array
    {
        if (! $r) {
            return [];
        }

        $out = [];
        $records = DigitalSignature::where('signable_type', WatReview::class)->where('signable_id', $r->id)
            ->with('signer')->orderBy('signed_at')->get();
        foreach ($records as $sig) {
            if ((int) ($sig->metadata['cycle'] ?? 1) !== (int) $r->cycle || empty($sig->metadata['stage'])) {
                continue;
            }
            $out[$sig->metadata['stage']] = [
                'uri' => $sig->signer ? $this->signatures->getSignatureDataUri($sig->signer) : null,
                'name' => $sig->signer ? $this->names->formal($sig->signer) : null,
                'position' => $sig->signer?->position,
                'signed_at' => $sig->signed_at?->toIso8601String(),
                'token' => $sig->verification_token,
                'on_behalf_of_name' => $sig->metadata['on_behalf_of_name'] ?? null,
            ];
        }

        return $out;
    }

    private function formalName(?User $user): ?string
    {
        return $user ? $this->names->formal($user) : null;
    }

    /** Three-step route for the stepper / Inbox drawer (shape of ApprovalTimeline steps). */
    public function timeline(WatReview $r): array
    {
        $r->loadMissing(['coordinatorUser', 'acidaaUser', 'coordinatorBy', 'acidaaBy', 'cidBy']);
        $sigs = $this->signaturesFor($r);
        $coordinatorId = (int) ($r->coordinator_by_id ?: $r->coordinator_user_id);
        $acidaaRequired = $r->acidaa_at !== null
            || ($r->acidaa_user_id !== null && (int) $r->acidaa_user_id !== $coordinatorId);
        $state = fn (bool $required, $at, bool $current) => ! $required ? 'skipped' : ($at ? 'done' : ($current ? 'current' : 'pending'));
        $open = in_array($r->status, [WatReview::STATUS_OPEN, WatReview::STATUS_IN_REVIEW, WatReview::STATUS_LEGACY, WatReview::STATUS_AMENDED], true);

        return [
            ['key' => 'coordinator', 'label' => 'Consolidated by', 'position' => 'Homeroom Coordinator',
                'name' => $this->formalName($r->coordinatorBy ?? $r->coordinatorUser), 'at' => $r->coordinator_at?->toISOString(),
                'state' => $state(true, $r->coordinator_at, $open),
                'note' => $r->coordinator_user_id ? null : 'No coordinator assigned', 'verify_token' => $sigs[WatReview::STAGE_COORDINATOR]['token'] ?? null],
            ['key' => 'acidaa', 'label' => 'Reviewed by', 'position' => 'Assistant CID Chief for Academic Affairs',
                'name' => $this->formalName($r->acidaaBy ?? $r->acidaaUser), 'at' => $r->acidaa_at?->toISOString(),
                'state' => $state($acidaaRequired, $r->acidaa_at, $r->status === WatReview::STATUS_COORDINATOR_REVIEWED),
                'note' => $acidaaRequired ? null : 'Not required', 'verify_token' => $sigs[WatReview::STAGE_ACIDAA]['token'] ?? null],
            ['key' => 'cid', 'label' => 'Approved by', 'position' => 'Curriculum and Instruction Division Chief',
                'name' => $this->formalName($r->cidBy ?? $this->cidChiefFor($r->school_year_id)), 'at' => $r->cid_at?->toISOString(),
                'state' => $state(true, $r->cid_at, $r->status === WatReview::STATUS_ACIDAA_REVIEWED),
                'note' => null, 'verify_token' => $sigs[WatReview::STAGE_CID]['token'] ?? null],
        ];
    }

    /** Human label for a status. */
    public static function statusLabel(?string $status): string
    {
        return match ($status) {
            null, WatReview::STATUS_OPEN => 'Open',
            WatReview::STATUS_IN_REVIEW => 'Revisions requested',
            WatReview::STATUS_COORDINATOR_REVIEWED => 'Awaiting ACIDAA',
            WatReview::STATUS_ACIDAA_REVIEWED => 'Awaiting CID Chief',
            WatReview::STATUS_APPROVED => 'Approved',
            WatReview::STATUS_LEGACY => 'Reviewed (legacy)',
            WatReview::STATUS_AMENDED => 'Revision — awaiting Coordinator',
            default => ucfirst(str_replace('_', ' ', $status)),
        };
    }
}

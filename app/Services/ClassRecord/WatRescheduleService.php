<?php

namespace App\Services\ClassRecord;

use App\Jobs\NotifyWatRescheduleStudentsJob;
use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\ClassRecordAssessment;
use App\Models\ClassRecord\ClassRecordScore;
use App\Models\ClassRecord\ClassRecordStudent;
use App\Models\ClassRecord\WatReschedule;
use App\Models\ClassRecord\WatReview;
use App\Models\ClassRecord\WatReviewComment;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Teacher-initiated rescheduling of one plotted assessment date in the Weekly Assessment Tracker.
 *
 *   Teacher requests (date unchanged, students told "pending approval")
 *     → Homeroom Coordinator accepts (date moves) or rejects (students told it stays)
 *     → a signed/approved week touched by the move is flagged, the coordinator generates the updated WAT
 *       (WatReviewService::amend), signs it, and ACIDAA / CID Chief approve it again
 *     → students get the "confirmed" notice once every touched week is approved again.
 *
 * Only LATER dates are allowed. The Wednesday plotting deadline and the week lock do not apply to the move
 * itself (that is the point of the flow); the daily/weekly caps, schedule-day and no-scores rules do.
 */
class WatRescheduleService
{
    public function __construct(
        private readonly WatLockService $lock,
        private readonly WatNotifier $notifier,
    ) {}

    // ── Validation (shared by preview, request and accept) ────────────────────

    /**
     * Throws HttpException(422) with a teacher-readable message when the move is not allowed.
     *
     * @return array{record: ClassRecord, assessment: ClassRecordAssessment, quarter: int}
     */
    public function validate(ClassRecordAssessment $assessment, string $from, string $to, User $user, ?WatReschedule $ignore = null): array
    {
        $assessment->loadMissing('quarter.classRecord', 'gradingCategory', 'dates');
        $quarter = $assessment->quarter;
        $record = $quarter?->classRecord;
        abort_if(! $record, 404, 'Assessment not found.');

        $isAdmin = $user->hasPermission('class-records.admin');
        abort_unless($record->canEdit($user, $assessment->gradingCategory?->subject_id), 403, 'Only the subject teacher of this class record can reschedule its assessments.');
        abort_if(! $record->isCurrentSchoolYear(), 422, 'This class record is from a past school year and is read-only.');
        abort_if($quarter->is_locked, 422, 'This quarter is locked.');

        $from = Carbon::parse($from)->toDateString();
        $to = Carbon::parse($to)->toDateString();
        $existing = $assessment->activityDateStrings();
        abort_if(! $existing->contains($from), 422, 'That assessment is no longer scheduled on the date you are moving from. Refresh the page.');
        abort_if($to <= $from, 422, 'An assessment can only be moved to a later date.');
        abort_if(Carbon::parse($to)->isWeekend(), 422, 'Pick a weekday (Monday to Friday).');
        abort_if($existing->contains($to), 422, 'This assessment is already scheduled on that date.');

        if (! $isAdmin) {
            // On acceptance the original day may already be behind us (the class was cancelled that morning).
            abort_if(! $ignore && Carbon::parse($from)->isBefore(now()->startOfDay()), 422, 'This assessment date has already passed and cannot be rescheduled.');
            abort_if(
                ClassRecordScore::where('class_record_assessment_id', $assessment->id)->whereNotNull('score')->exists(),
                422,
                'Scores are already recorded for this assessment, so it cannot be rescheduled.',
            );
        }

        $duplicate = WatReschedule::where('class_record_assessment_id', $assessment->id)
            ->where('from_date', $from)->where('status', WatReschedule::STATUS_PENDING)
            ->when($ignore, fn ($q) => $q->whereKeyNot($ignore->id))->exists();
        abort_if($duplicate, 422, 'A reschedule request for this assessment date is already waiting for the Homeroom Coordinator.');

        $qNo = (int) $quarter->quarter;
        $exempt = WatRuleService::isExamExempt($assessment->assessment_type, (int) $record->school_year_id, $qNo, $to);

        if (! $isAdmin && ! $exempt) {
            $meets = WatRuleService::meetsOnDate(
                $assessment->gradingCategory?->subject_id ?? $record->subject_id,
                $record->section_id,
                (int) $record->school_year_id,
                $to,
            );
            abort_if($meets === false, 422, Carbon::parse($to)->format('l, M d').' is not a day this class meets — pick a day with a scheduled class.');
        }

        if (! $isAdmin && ! $exempt && $assessment->is_graded) {
            $this->assertWithinCaps($assessment, $record, $to);
        }

        return ['record' => $record, 'assessment' => $assessment, 'quarter' => $qNo];
    }

    private function assertWithinCaps(ClassRecordAssessment $assessment, ClassRecord $record, string $to): void
    {
        $grade = $record->section?->levelid;
        if ($grade === null || ! WatRuleService::countsTowardGradedCap($assessment->gradingCategory)) {
            return;
        }

        $row = [[
            'activity_date' => $to,
            'is_major' => (bool) $assessment->is_major,
            'is_graded' => true,
            'assessment_key' => $assessment->id,
            'section_id' => $record->section_id,
            'subject_id' => $record->subject_id,
            'subject_type' => $record->subject?->subject_type,
        ]];
        $replaced = [$assessment->id];

        $day = WatRuleService::gradeCountsOnDate($record->section_id, (int) $grade, (int) $record->school_year_id, $to, $replaced, $row);
        $formatted = Carbon::parse($to)->format('M d, Y');
        abort_if($day['graded'] > WatRuleService::DAILY_GRADED_MAX, 422, "This section would have {$day['graded']} graded assessments on {$formatted} — the WAT limit is ".WatRuleService::DAILY_GRADED_MAX.' per day.');
        abort_if($day['major'] > WatRuleService::DAILY_MAJOR_MAX, 422, "This section would have {$day['major']} major assessments on {$formatted} — the WAT limit is ".WatRuleService::DAILY_MAJOR_MAX.' per day.');

        $week = WatLockService::monday($to);
        $wk = WatRuleService::gradeCountsInWeek($record->section_id, (int) $grade, (int) $record->school_year_id, $week, $replaced, $row);
        $label = Carbon::parse($week)->format('M d').'–'.Carbon::parse($week)->addDays(4)->format('M d, Y');
        abort_if($wk['graded'] > WatRuleService::WEEKLY_GRADED_MAX, 422, "This section would have {$wk['graded']} graded assessments in the week of {$label} — the WAT limit is ".WatRuleService::WEEKLY_GRADED_MAX.' per week.');
        abort_if($wk['major'] > WatRuleService::WEEKLY_MAJOR_MAX, 422, "This section would have {$wk['major']} major assessments in the week of {$label} — the WAT limit is ".WatRuleService::WEEKLY_MAJOR_MAX.' per week.');
    }

    /**
     * What the teacher is told before confirming: how many students will be notified and which signed
     * WATs will need revising.
     *
     * @return array{students: int, announced: bool, weeks: array<int, array{week: string, label: string, status: string}>}
     */
    public function impact(ClassRecordAssessment $assessment, string $from, string $to): array
    {
        $assessment->loadMissing('quarter.classRecord');
        $record = $assessment->quarter->classRecord;
        $weeks = [];
        foreach (array_unique([WatLockService::monday($from), WatLockService::monday($to)]) as $monday) {
            foreach ($this->lock->lockingReviews($record->section_id, (int) $record->school_year_id, $monday) as $review) {
                $weeks[] = [
                    'week' => $monday,
                    'label' => app(WatNotifier::class)->label($review),
                    'status' => WatReviewService::statusLabel($review->status),
                ];
            }
        }

        return [
            'students' => $this->recipients($assessment)->count(),
            'announced' => $this->lock->lockingReviews($record->section_id, (int) $record->school_year_id, $from)->isNotEmpty(),
            'weeks' => $weeks,
        ];
    }

    // ── Teacher: request / cancel ─────────────────────────────────────────────

    public function request(ClassRecordAssessment $assessment, string $from, string $to, string $reasonCode, ?string $note, User $user): WatReschedule
    {
        abort_if(! array_key_exists($reasonCode, WatReschedule::REASONS), 422, 'Choose a reason for the reschedule.');
        $note = filled($note) ? trim($note) : null;
        abort_if($reasonCode === 'other' && ! $note, 422, 'Describe the reason for the reschedule.');

        ['record' => $record] = $this->validate($assessment, $from, $to, $user);
        $from = Carbon::parse($from)->toDateString();
        $to = Carbon::parse($to)->toDateString();

        $reschedule = WatReschedule::create([
            'class_record_assessment_id' => $assessment->id,
            'class_record_id' => $record->id,
            'section_id' => (int) $record->section_id,
            'school_year_id' => (int) $record->school_year_id,
            'from_date' => $from, 'to_date' => $to,
            'from_week' => WatLockService::monday($from), 'to_week' => WatLockService::monday($to),
            'reason_code' => $reasonCode, 'reason_note' => $note,
            'status' => WatReschedule::STATUS_PENDING,
            'announced' => $this->lock->lockingReviews($record->section_id, (int) $record->school_year_id, $from)->isNotEmpty(),
            'requested_by_id' => $user->id,
        ]);

        $this->notifier->rescheduleRequested($reschedule, $user, $this->coordinators($reschedule));
        $this->notifyStudents($reschedule, NotifyWatRescheduleStudentsJob::REQUESTED);

        return $reschedule;
    }

    public function cancel(WatReschedule $reschedule, User $user): WatReschedule
    {
        abort_unless((int) $reschedule->requested_by_id === (int) $user->id || $user->isSuperAdmin(), 403, 'Only the teacher who filed this request can withdraw it.');
        $this->closePending($reschedule, WatReschedule::STATUS_CANCELLED, $user, null);

        $this->notifier->rescheduleCancelled($reschedule, $user, $this->coordinators($reschedule));
        $this->notifyStudents($reschedule, NotifyWatRescheduleStudentsJob::DECLINED);

        return $reschedule;
    }

    // ── Coordinator: accept / reject ──────────────────────────────────────────

    /** May $user decide on this request? Any coordinator of a homeroom whose WAT contains the assessment, or an Administrator. */
    public function canDecide(User $user, WatReschedule $reschedule): bool
    {
        if ($user->isSuperAdmin()) {
            return true;
        }
        $reviews = app(WatReviewService::class);
        foreach ($this->lock->coveringSectionIds($reschedule->section_id, (int) $reschedule->school_year_id) as $sectionId) {
            if ($reviews->canCoordinate($user, (int) $sectionId, (int) $reschedule->school_year_id)) {
                return true;
            }
        }

        return false;
    }

    public function accept(WatReschedule $reschedule, User $user): WatReschedule
    {
        abort_unless($this->canDecide($user, $reschedule), 403, 'Only the Homeroom Coordinator of this section can accept a reschedule.');

        $assessment = ClassRecordAssessment::with('quarter.classRecord', 'gradingCategory', 'dates')->find($reschedule->class_record_assessment_id);
        abort_if(! $assessment, 422, 'This assessment no longer exists.');
        $requester = User::find($reschedule->requested_by_id);

        // The caps and the no-scores rule are checked again against today's data; the requester's access was checked when they filed.
        $this->validate($assessment, $reschedule->from_date->toDateString(), $reschedule->to_date->toDateString(), $requester ?? $user, $reschedule);

        $flagged = collect();
        DB::transaction(function () use ($reschedule, $assessment, $user, &$flagged) {
            $this->closePending($reschedule, WatReschedule::STATUS_ACCEPTED, $user, null);
            $this->applyMove($assessment, $reschedule->from_date->toDateString(), $reschedule->to_date->toDateString());
            $flagged = $this->flagSignedWeeks($reschedule, $assessment);
        });

        $this->notifier->rescheduleAccepted($reschedule, $user, $flagged);

        if ($flagged->isEmpty()) {
            $this->notifyStudents($reschedule, NotifyWatRescheduleStudentsJob::CONFIRMED);
        }

        return $reschedule->fresh();
    }

    public function reject(WatReschedule $reschedule, User $user, string $reason): WatReschedule
    {
        abort_unless($this->canDecide($user, $reschedule), 403, 'Only the Homeroom Coordinator of this section can decline a reschedule.');
        $reason = trim($reason);
        abort_if($reason === '', 422, 'Tell the teacher why the reschedule is declined.');

        $this->closePending($reschedule, WatReschedule::STATUS_REJECTED, $user, $reason);

        $this->notifier->rescheduleRejected($reschedule, $user);
        $this->notifyStudents($reschedule, NotifyWatRescheduleStudentsJob::DECLINED);

        return $reschedule;
    }

    /** Atomic pending → final transition; a double click or a competing coordinator gets a 409. */
    private function closePending(WatReschedule $reschedule, string $status, User $by, ?string $note): void
    {
        $n = WatReschedule::whereKey($reschedule->id)->where('status', WatReschedule::STATUS_PENDING)->update([
            'status' => $status, 'decided_by_id' => $by->id, 'decided_at' => now(), 'decision_note' => $note, 'updated_at' => now(),
        ]);
        abort_if($n !== 1, 409, 'This request was just handled by someone else. Refresh the page.');
        $reschedule->forceFill(['status' => $status, 'decided_by_id' => $by->id, 'decided_at' => now(), 'decision_note' => $note])->syncOriginal();
    }

    /** Swap one occurrence date, keeping the original plotted_at so a reschedule never reads as late plotting. */
    private function applyMove(ClassRecordAssessment $assessment, string $from, string $to): void
    {
        $plottedAt = $assessment->dates->first(fn ($d) => $d->activity_date->toDateString() === $from)?->plotted_at
            ?? $assessment->plotted_at;

        $dates = $assessment->activityDateStrings()->reject(fn ($d) => $d === $from)->push($to)->all();
        $assessment->syncActivityDates($dates);

        if ($plottedAt) {
            $assessment->dates()->whereDate('activity_date', $to)->update(['plotted_at' => $plottedAt]);
            if ($assessment->activity_date?->toDateString() === $to) {
                $assessment->update(['plotted_at' => $plottedAt]);
            }
        }
    }

    // ── Review bookkeeping ────────────────────────────────────────────────────

    /**
     * Flags every signed/approved WAT the move touched (old week and new week, pooled homerooms included) as
     * needing a regenerated, re-signed version, and leaves an audit note on each.
     *
     * @return Collection<int, WatReview>
     */
    private function flagSignedWeeks(WatReschedule $reschedule, ClassRecordAssessment $assessment): Collection
    {
        $record = $assessment->quarter->classRecord;
        $requester = User::find($reschedule->requested_by_id);
        $flagged = collect();

        foreach ([$reschedule->from_date->toDateString(), $reschedule->to_date->toDateString()] as $date) {
            foreach ($this->lock->lockingReviews($record->section_id, (int) $record->school_year_id, $date) as $review) {
                if ($flagged->has($review->id)) {
                    continue;
                }
                $flagged->put($review->id, $review);
                if (! $review->revision_pending_at) {
                    $review->forceFill(['revision_pending_at' => now()])->save();
                }
                // Students hear about this move through the reschedule notices; re-baseline what they were
                // last told so a later Administrator edit is not announced together with it.
                if ($review->students_schedule_snapshot !== null) {
                    $review->forceFill(['students_schedule_snapshot' => app(WatStudentScheduleService::class)->snapshot($review)])->save();
                }
                DB::table('wat_reschedule_reviews')->updateOrInsert(
                    ['wat_reschedule_id' => $reschedule->id, 'wat_review_id' => $review->id],
                    ['covered_cycle' => null, 'created_at' => now(), 'updated_at' => now()],
                );
                WatReviewComment::create([
                    'wat_review_id' => $review->id, 'author_id' => $reschedule->decided_by_id, 'kind' => WatReviewComment::KIND_RESCHEDULE,
                    'cycle' => $review->cycle,
                    'body' => mb_substr("Reschedule accepted: {$record->subject_name} — {$assessment->title} moved from "
                        .$reschedule->from_date->format('M j').' to '.$reschedule->to_date->format('M j, Y')
                        .' (requested by '.($requester?->name ?? 'a teacher').'; '.$reschedule->reasonLabel().').', 0, 2000),
                ]);
            }
        }

        return $flagged;
    }

    /** The coordinator signed (or regenerated and signed) this review: its accepted reschedules are now covered. */
    public function markCovered(WatReview $review): void
    {
        DB::table('wat_reschedule_reviews')->where('wat_review_id', $review->id)->whereNull('covered_cycle')
            ->update(['covered_cycle' => $review->cycle, 'updated_at' => now()]);
    }

    /** A review just reached "approved": tell students about every reschedule that is now fully approved. */
    public function confirmStudentsFor(WatReview $review): void
    {
        $ids = DB::table('wat_reschedule_reviews')->where('wat_review_id', $review->id)->pluck('wat_reschedule_id');
        foreach (WatReschedule::whereIn('id', $ids)->where('status', WatReschedule::STATUS_ACCEPTED)->whereNull('students_confirmed_at')->get() as $reschedule) {
            $open = DB::table('wat_reschedule_reviews as rr')
                ->join('wat_reviews as r', 'r.id', '=', 'rr.wat_review_id')
                ->where('rr.wat_reschedule_id', $reschedule->id)
                ->where(fn ($q) => $q->whereNull('rr.covered_cycle')
                    ->orWhere('r.status', '<>', WatReview::STATUS_APPROVED)
                    ->orWhereColumn('r.cycle', '<', 'rr.covered_cycle'))
                ->exists();
            if (! $open) {
                $this->notifyStudents($reschedule, NotifyWatRescheduleStudentsJob::CONFIRMED);
            }
        }
    }

    // ── People ────────────────────────────────────────────────────────────────

    /**
     * Homeroom Coordinators whose WAT contains this assessment (one per covering homeroom), de-duplicated by
     * person; section_id is the homeroom whose WAT page that coordinator should open.
     *
     * @return Collection<int, array{user: User, section_id: int}>
     */
    public function coordinators(WatReschedule $reschedule): Collection
    {
        $reviews = app(WatReviewService::class);

        return collect($this->lock->coveringSectionIds($reschedule->section_id, (int) $reschedule->school_year_id))
            ->map(fn ($sectionId) => ['user' => $reviews->coordinatorFor((int) $sectionId, (int) $reschedule->school_year_id), 'section_id' => (int) $sectionId])
            ->filter(fn ($row) => $row['user'])->unique(fn ($row) => $row['user']->id)->values();
    }

    /** Active students on the class record's roster for the assessment's quarter. */
    public function recipients(ClassRecordAssessment $assessment): Collection
    {
        return ClassRecordStudent::with('student')
            ->where('class_record_quarter_id', $assessment->class_record_quarter_id)
            ->where('is_active', true)->whereNotNull('student_id')
            ->get()->pluck('student')->filter()->unique('id')->values();
    }

    private function notifyStudents(WatReschedule $reschedule, string $phase): void
    {
        // Students who were never told about the original date have nothing to correct.
        if (! $reschedule->announced) {
            return;
        }
        try {
            NotifyWatRescheduleStudentsJob::dispatch((int) $reschedule->id, $phase);
        } catch (\Throwable $e) {
            logger()->error('WAT reschedule student notice dispatch failed', ['wat_reschedule_id' => $reschedule->id, 'phase' => $phase, 'error' => $e->getMessage()]);
        }
    }

    /** Request rows for the WAT review panel of one homeroom-week (old week or new week). */
    public function forWeek(int $sectionId, int $schoolYearId, string $weekStart): Collection
    {
        $monday = WatLockService::monday($weekStart);

        return WatReschedule::with(['assessment:id,title', 'classRecord:id,subject_name,category_label', 'requestedBy:id,name', 'decidedBy:id,name'])
            ->where('school_year_id', $schoolYearId)
            ->where(fn ($q) => $q->where('from_week', $monday)->orWhere('to_week', $monday))
            ->whereIn('status', [WatReschedule::STATUS_PENDING, WatReschedule::STATUS_ACCEPTED, WatReschedule::STATUS_REJECTED])
            ->orderByDesc('id')->get()
            ->filter(fn (WatReschedule $r) => in_array($sectionId, $this->lock->coveringSectionIds($r->section_id, $schoolYearId), true))
            ->values();
    }

    /**
     * Accepted reschedules the current revision of a WAT was generated for — what ACIDAA / the CID Chief
     * must look at, and what the printed form lists under "Changes in this revision".
     *
     * @return array<int, array{subject: ?string, title: ?string, teacher: ?string, from: string, to: string, reason: string}>
     */
    public function revisionChanges(WatReview $review): array
    {
        if ((int) $review->revision_no < 1) {
            return [];
        }
        $ids = DB::table('wat_reschedule_reviews')
            ->where('wat_review_id', $review->id)->where('covered_cycle', $review->cycle)->pluck('wat_reschedule_id');

        return WatReschedule::with(['assessment:id,title', 'classRecord:id,subject_name,category_label', 'requestedBy:id,name'])
            ->whereIn('id', $ids)->orderBy('from_date')->get()
            ->map(fn (WatReschedule $r) => [
                'subject' => $r->classRecord?->category_label ? $r->classRecord->subject_name.' — '.$r->classRecord->category_label : $r->classRecord?->subject_name,
                'title' => $r->assessment?->title,
                'teacher' => $r->requestedBy?->name,
                'from' => $r->from_date->format('D, M j'),
                'to' => $r->to_date->format('D, M j'),
                'reason' => $r->reasonLabel(),
            ])->all();
    }

    public static function present(WatReschedule $r): array
    {
        return [
            'id' => $r->id,
            'status' => $r->status,
            'subject' => $r->classRecord?->subject_name,
            'title' => $r->assessment?->title,
            'teacher' => $r->requestedBy?->name,
            'from_date' => $r->from_date->toDateString(),
            'to_date' => $r->to_date->toDateString(),
            'reason' => $r->reasonLabel(),
            'note' => $r->reason_note,
            'decided_by' => $r->decidedBy?->name,
            'decision_note' => $r->decision_note,
            'at' => $r->created_at?->toISOString(),
        ];
    }
}

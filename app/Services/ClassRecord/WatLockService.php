<?php

namespace App\Services\ClassRecord;

use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\WatReview;
use App\Models\FacultyLoading\Section;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;

/**
 * Teacher edit-lock for the Weekly Assessment Tracker.
 *
 * A section-week is locked once its Homeroom Coordinator has signed it (coordinator_reviewed or any
 * later status). Every writer of assessments / ILA dates must go through here — a lock enforced in
 * only some of the write paths is no lock at all.
 *
 * Pooling: Science Core / Elective synthetic sections (SCI- / ELEC-) appear in EVERY real homeroom's
 * WAT at their grade (see WatRuleService::poolSectionIds()), so a record in one is locked as soon as
 * ANY homeroom at that grade has signed that week. A homeroom record is covered only by its own WAT.
 *
 * Only the Administrator role may modify a locked week; class-records.admin (which the CID Chief
 * holds) deliberately may not.
 *
 * One exception: a teacher may still correct an existing assessment's TITLE and MAX SCORE in a signed
 * week (dates, category, graded flag and the set of assessments stay locked). That path skips the lock
 * check in ClassRecordAssessmentController::upsert and is recorded through
 * WatReviewService::recordPostReviewEdits() — audit note, notification, no re-review.
 */
class WatLockService
{
    public static function monday(string|Carbon $date): string
    {
        return Carbon::parse($date)->startOfWeek(Carbon::MONDAY)->toDateString();
    }

    /**
     * The homeroom section ids whose WAT contains assessments recorded against $sectionId.
     *
     * @return array<int>
     */
    public function coveringSectionIds(?int $sectionId, int $schoolYearId): array
    {
        if (! $sectionId) {
            return [];
        }

        $section = Section::find($sectionId, ['id', 'levelid', 'sectionname']);
        $isSynthetic = $section
            && (str_starts_with((string) $section->sectionname, 'SCI-') || str_starts_with((string) $section->sectionname, 'ELEC-'));

        if (! $isSynthetic) {
            return [$sectionId];
        }

        return Section::where('levelid', $section->levelid)
            ->where('sectionname', 'not like', 'SCI-%')
            ->where('sectionname', 'not like', 'ELEC-%')
            ->where(fn ($q) => $q->where('syid', $schoolYearId)->orWhere('school_year_id', $schoolYearId))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /** The locking review (coordinator_reviewed or later) covering this section on this date, if any. */
    public function lockingReview(?int $sectionId, int $schoolYearId, string|Carbon $date): ?WatReview
    {
        return $this->lockingReviews($sectionId, $schoolYearId, $date)->first();
    }

    /**
     * Every locking review (coordinator_reviewed or later) covering this section on this date. More than
     * one for a pooled Science Core / Elective record whose grade has several signed homerooms.
     *
     * @return \Illuminate\Support\Collection<int, WatReview>
     */
    public function lockingReviews(?int $sectionId, int $schoolYearId, string|Carbon $date): \Illuminate\Support\Collection
    {
        $covering = $this->coveringSectionIds($sectionId, $schoolYearId);
        if ($covering === []) {
            return collect();
        }

        return WatReview::where('school_year_id', $schoolYearId)
            ->where('week_start', self::monday($date))
            ->whereIn('section_id', $covering)
            ->whereIn('status', WatReview::LOCKED_STATUSES)
            ->get();
    }

    /**
     * True while the coordinator has requested revisions for this section-week and not yet signed it:
     * teachers may then plot/re-date inside it even though the Wednesday 12 NN plotting deadline passed.
     */
    public function revisionWindowOpen(?int $sectionId, int $schoolYearId, string|Carbon $date): bool
    {
        $covering = $this->coveringSectionIds($sectionId, $schoolYearId);
        if ($covering === []) {
            return false;
        }

        return WatReview::where('school_year_id', $schoolYearId)
            ->where('week_start', self::monday($date))
            ->whereIn('section_id', $covering)
            ->where('status', WatReview::STATUS_IN_REVIEW)
            ->exists();
    }

    /** The Wednesday deadline rule, minus the coordinator-opened revision window. */
    public function plottingDeadlineViolated(?int $sectionId, int $schoolYearId, string|Carbon $date): bool
    {
        $date = Carbon::parse($date)->toDateString();

        return WatRuleService::violatesPlottingDeadline($date)
            && ! $this->revisionWindowOpen($sectionId, $schoolYearId, $date);
    }

    public function bypasses(?User $user = null): bool
    {
        $user ??= Auth::user();

        return (bool) $user?->isSuperAdmin();
    }

    /**
     * Null when every date is editable, otherwise the message to show the teacher.
     *
     * @param  iterable<string|Carbon>  $dates
     */
    public function lockedMessage(?int $sectionId, int $schoolYearId, iterable $dates, ?User $user = null): ?string
    {
        if ($this->bypasses($user)) {
            return null;
        }

        foreach (collect($dates)->filter()->map(fn ($d) => self::monday($d))->unique() as $monday) {
            if ($this->lockingReview($sectionId, $schoolYearId, $monday)) {
                $label = Carbon::parse($monday)->format('M d').'–'.Carbon::parse($monday)->addDays(4)->format('M d, Y');

                return "The Weekly Assessment Tracker for {$label} has already been reviewed and signed by the Homeroom Coordinator, so it is locked. To move an assessment to a later date, file a Reschedule request from My WAT Tracker. For any other change, ask the Assistant CID Chief for Academic Affairs or the CID Chief to return it for revision.";
            }
        }

        return null;
    }

    public function lockedMessageForRecord(ClassRecord $record, iterable $dates, ?User $user = null): ?string
    {
        return $this->lockedMessage($record->section_id, (int) $record->school_year_id, $dates, $user);
    }

    /**
     * Every date a class record contributes to the WAT (plotted assessments + non-graded ILA dates),
     * archived or not — what archiving or restoring it would add to / remove from the tracker.
     *
     * @return \Illuminate\Support\Collection<int, string>
     */
    public function recordDates(ClassRecord $record): \Illuminate\Support\Collection
    {
        $assessmentDates = \App\Models\ClassRecord\ClassRecordAssessment::with('dates')
            ->whereHas('quarter', fn ($q) => $q->where('class_record_id', $record->id))
            ->get()
            ->flatMap(fn ($a) => $a->activityDateStrings());

        $ilaDates = \App\Models\ClassRecord\ClassRecordIlaDate::where('is_graded', false)
            ->whereHas('quarter', fn ($q) => $q->where('class_record_id', $record->id))
            ->pluck('date')
            ->map(fn ($d) => Carbon::parse($d)->toDateString());

        return $assessmentDates->concat($ilaDates)->unique()->values();
    }

    /**
     * Locked and revision-window Mondays for a section's WAT pool — handed to the class-record page so
     * its date pickers can grey out reviewed weeks and lift the Wednesday cutoff where the coordinator
     * asked for revisions. The server re-checks every write regardless.
     *
     * @return array{locked: array<int, string>, revision: array<int, string>}
     */
    public function weekFlags(?int $sectionId, int $schoolYearId): array
    {
        $covering = $this->coveringSectionIds($sectionId, $schoolYearId);
        if ($covering === []) {
            return ['locked' => [], 'revision' => []];
        }

        $rows = WatReview::where('school_year_id', $schoolYearId)
            ->whereIn('section_id', $covering)
            ->whereIn('status', array_merge(WatReview::LOCKED_STATUSES, [WatReview::STATUS_IN_REVIEW]))
            ->get(['status', 'week_start']);

        return [
            'locked' => $rows->whereIn('status', WatReview::LOCKED_STATUSES)->map(fn ($r) => $r->week_start->toDateString())->unique()->values()->all(),
            'revision' => $rows->where('status', WatReview::STATUS_IN_REVIEW)->map(fn ($r) => $r->week_start->toDateString())->unique()->values()->all(),
        ];
    }

    /**
     * Locked flag per date, for the calendar UI. Keyed by Y-m-d.
     *
     * @param  iterable<string>  $dates
     * @return array<string, bool>
     */
    public function lockMap(?int $sectionId, int $schoolYearId, iterable $dates): array
    {
        $covering = $this->coveringSectionIds($sectionId, $schoolYearId);
        $dates = collect($dates)->map(fn ($d) => Carbon::parse($d)->toDateString())->unique()->values();
        if ($covering === [] || $dates->isEmpty()) {
            return [];
        }

        $lockedWeeks = WatReview::where('school_year_id', $schoolYearId)
            ->whereIn('section_id', $covering)
            ->whereIn('week_start', $dates->map(fn ($d) => self::monday($d))->unique()->all())
            ->whereIn('status', WatReview::LOCKED_STATUSES)
            ->get()
            ->map(fn ($r) => $r->week_start->toDateString())
            ->flip();

        return $dates->mapWithKeys(fn ($d) => [$d => $lockedWeeks->has(self::monday($d))])->all();
    }
}

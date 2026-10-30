<?php

namespace App\Services\ClassRecord;

use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\ClassRecordAssessment;
use App\Models\ClassRecord\ClassRecordScore;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Keeps the copies of one calendar plot (class_record_assessments.plot_group_id) identical across the
 * teacher's sections: "same assessment, same day, every section". A change to one copy is planned against
 * every other copy first and either applied to all of them or rejected, naming each blocking section.
 */
class PlotGroupSyncService
{
    public function __construct(private readonly WatLockService $watLock) {}

    /** @return Collection<int, ClassRecordAssessment> */
    public function siblingsOf(ClassRecordAssessment $assessment): Collection
    {
        if (! $assessment->plot_group_id) {
            return collect();
        }

        return ClassRecordAssessment::with(['quarter.classRecord.section', 'gradingCategory.gradingOption', 'dates'])
            ->where('plot_group_id', $assessment->plot_group_id)
            ->where('id', '<>', $assessment->id)
            ->get();
    }

    /**
     * Operations that carry an edit of $existing over to its linked copies. Empty when nothing relevant changed.
     *
     * @param  array  $item  title, max_score, is_graded, grading_category_id, activity_dates (normalised, sorted)
     * @return array<int, array>
     */
    public function planEdit(ClassRecordAssessment $existing, array $item, User $user): array
    {
        $oldDates = $existing->activityDateStrings()->sort()->values()->all();
        $newDates = collect($item['activity_dates'])->sort()->values()->all();
        $datesChanged = $oldDates !== $newDates;
        $titleChanged = $existing->title !== $item['title'];
        $maxChanged = abs((float) $existing->max_score - (float) $item['max_score']) > 0.0001;
        $structural = (int) $existing->grading_category_id !== (int) $item['grading_category_id']
            || (bool) $existing->is_graded !== (bool) $item['is_graded'];

        if (! $datesChanged && ! $titleChanged && ! $maxChanged && ! $structural) {
            return [];
        }

        $siblings = $this->siblingsOf($existing);
        if ($siblings->isEmpty()) {
            return [];
        }

        $blocked = [];
        $ops = [];
        $isAdmin = $user->hasPermission('class-records.admin');

        if ($structural) {
            throw ValidationException::withMessages(['assessments' => "\"{$existing->title}\" is plotted in "
                .($siblings->count() + 1).' sections, so its category or graded setting cannot be changed on one of them. Remove it and plot it again.']);
        }

        foreach ($siblings as $sibling) {
            $record = $sibling->quarter?->classRecord;
            $label = $record?->year_level_section ?: "Class Record #{$sibling->id}";

            if ($reason = $this->cannotEdit($record, $sibling, $user)) {
                $blocked[] = "{$label}: {$reason}";

                continue;
            }

            $siblingDates = $sibling->activityDateStrings()->sort()->values()->all();

            if ($datesChanged) {
                if ($message = $this->watLock->lockedMessageForRecord($record, collect($siblingDates)->merge($newDates)->unique()->values(), $user)) {
                    $blocked[] = "{$label}: {$message}";

                    continue;
                }
                if ($reason = $this->dateProblem($record, $sibling, $siblingDates, $newDates, $isAdmin, $isAdmin || $record->isCoordinatorOnly($user))) {
                    $blocked[] = "{$label}: {$reason}";

                    continue;
                }
            }

            // Every update op below writes max_score, so this runs whether or not the dates changed too.
            if ($maxChanged && $sibling->is_graded) {
                $highest = ClassRecordScore::where('class_record_assessment_id', $sibling->id)->whereNotNull('score')->max('score');
                if ($highest !== null && $record->isCoordinatorOnly($user)) {
                    $blocked[] = "{$label}: it already has scores, and scores are read-only for the Homeroom Coordinator.";

                    continue;
                }
                if ($highest !== null && (float) $item['max_score'] < (float) $highest) {
                    $blocked[] = "{$label}: a student already has a score of ".(float) $highest.', above the new Max Score.';

                    continue;
                }
            }

            $signedEdit = null;
            if (! $datesChanged && ($titleChanged || $maxChanged)) {
                if ($this->watLock->lockedMessageForRecord($record, $siblingDates) !== null) {
                    $signedEdit = [
                        'id' => (int) $sibling->id,
                        'dates' => $siblingDates,
                        'title_from' => (string) $sibling->title,
                        'title_to' => (string) $item['title'],
                        'max_from' => (float) $sibling->max_score,
                        'max_to' => $sibling->is_graded ? (float) $item['max_score'] : 0.0,
                        'graded' => (bool) $sibling->is_graded,
                    ];
                }
            }

            $ops[] = [
                'op' => 'update',
                'assessment' => $sibling,
                'record' => $record,
                'title' => $item['title'],
                'max_score' => $sibling->is_graded ? (float) $item['max_score'] : 0.0,
                'dates' => $datesChanged ? $newDates : null,
                'signed_edit' => $signedEdit,
            ];
        }

        $this->failIfBlocked($blocked);

        return $ops;
    }

    /**
     * Operations that remove the linked copies of $existing, or only $dates of them when given.
     *
     * @param  array<int, string>|null  $dates
     * @return array<int, array>
     */
    public function planRemoval(ClassRecordAssessment $existing, User $user, ?array $dates = null): array
    {
        $siblings = $this->siblingsOf($existing);
        $blocked = [];
        $ops = [];

        foreach ($siblings as $sibling) {
            $record = $sibling->quarter?->classRecord;
            $label = $record?->year_level_section ?: "Class Record #{$sibling->id}";

            if ($reason = $this->cannotEdit($record, $sibling, $user)) {
                $blocked[] = "{$label}: {$reason}";

                continue;
            }

            $siblingDates = $sibling->activityDateStrings()->all();
            $affected = $dates ?? $siblingDates;

            if ($message = $this->watLock->lockedMessageForRecord($record, $affected, $user)) {
                $blocked[] = "{$label}: {$message}";

                continue;
            }

            $remaining = $dates === null ? [] : array_values(array_diff($siblingDates, $dates));
            $hasScores = ClassRecordScore::where('class_record_assessment_id', $sibling->id)->whereNotNull('score')->exists();
            if ($hasScores && $remaining === []) {
                $blocked[] = "{$label}: \"{$sibling->title}\" already has scores entered. Clear them first.";

                continue;
            }

            $ops[] = $remaining === []
                ? ['op' => 'delete', 'assessment' => $sibling]
                : ['op' => 'dates', 'assessment' => $sibling, 'dates' => $remaining];
        }

        $this->failIfBlocked($blocked);

        return $ops;
    }

    /**
     * @param  array<int, array>  $ops
     * @return array<int, array{record: ClassRecord, edits: array}> signed-week metadata edits to audit, keyed by class record id
     */
    public function apply(array $ops): array
    {
        $signed = [];

        foreach ($ops as $op) {
            /** @var ClassRecordAssessment $assessment */
            $assessment = $op['assessment'];

            if ($op['op'] === 'delete') {
                $assessment->delete();

                continue;
            }
            if ($op['op'] === 'dates') {
                $assessment->syncActivityDates($op['dates']);

                continue;
            }

            $attributes = ['title' => $op['title'], 'max_score' => $op['max_score']];
            if ($op['dates'] !== null) {
                $attributes['activity_date'] = $op['dates'][0];
                $attributes['plotted_at'] = now();
            }
            $assessment->update($attributes);
            if ($op['dates'] !== null) {
                $assessment->syncActivityDates($op['dates']);
            }
            if ($op['signed_edit']) {
                $signed[$op['record']->id]['record'] = $op['record'];
                $signed[$op['record']->id]['edits'][] = $op['signed_edit'];
            }
        }

        return $signed;
    }

    private function cannotEdit(?ClassRecord $record, ClassRecordAssessment $sibling, User $user): ?string
    {
        if (! $record) {
            return 'its class record no longer exists.';
        }
        if ($record->isArchived()) {
            return 'its class record is archived.';
        }
        if (! $record->isCurrentSchoolYear()) {
            return 'its class record is from a past school year.';
        }
        if ($sibling->quarter?->is_locked) {
            return 'the quarter is locked.';
        }
        if (! $record->canEditSetup($user)) {
            return 'you do not have edit access to it.';
        }

        return null;
    }

    /** Deadline, class-day and WAT-cap checks for the dates a linked copy is about to gain. */
    private function dateProblem(ClassRecord $record, ClassRecordAssessment $sibling, array $oldDates, array $newDates, bool $isAdmin, bool $deadlineExempt = false): ?string
    {
        $added = array_values(array_diff($newDates, $oldDates));
        $quarterNumber = (int) $sibling->quarter?->quarter;

        if (! $isAdmin) {
            $removedCurrentWeek = collect($oldDates)->diff($newDates)->filter(fn ($d) => WatRuleService::isWithinScheduledWeek($d));
            if ($removedCurrentWeek->isNotEmpty()) {
                return "{$removedCurrentWeek->implode(', ')} is announced for the current week. Request deletion for that date instead.";
            }

            foreach ($added as $date) {
                if (! $deadlineExempt && $this->watLock->plottingDeadlineViolated($record->section_id, $record->school_year_id, $date)) {
                    return Carbon::parse($date)->format('M d, Y').' missed the plotting deadline for that week.';
                }
                if (! WatRuleService::isExamExempt($sibling->assessment_type, $record->school_year_id, $quarterNumber, $date)
                    && WatRuleService::meetsOnDate($record->subject_id, $record->section_id, $record->school_year_id, $date) === false) {
                    return "{$record->subject_name} has no scheduled class with this section on "
                        .Carbon::parse($date)->format('l, M d').'.';
                }
            }
        }

        $grade = $record->section?->levelid;
        if ($sibling->is_graded && $grade !== null && $added !== []) {
            $counted = collect($added)->reject(fn ($d) => WatRuleService::isExamExempt($sibling->assessment_type, $record->school_year_id, $quarterNumber, $d));
            $candidate = fn ($date) => [
                'assessment_key' => (string) $sibling->id,
                'activity_date' => $date,
                'section_id' => $record->section_id,
                'subject_id' => $record->subject_id,
                'subject_type' => $record->subject?->subject_type,
                'is_graded' => WatRuleService::countsTowardGradedCap($sibling->gradingCategory),
                'is_major' => (bool) $sibling->is_major,
            ];

            foreach ($counted as $date) {
                $day = WatRuleService::gradeCountsOnDate((int) $record->section_id, (int) $grade, (int) $record->school_year_id, $date, [$sibling->id], [$candidate($date)]);
                if ($day['graded'] > WatRuleService::DAILY_GRADED_MAX || ($sibling->is_major && $day['major'] > WatRuleService::DAILY_MAJOR_MAX)) {
                    return Carbon::parse($date)->format('M d, Y').' already has the maximum number of assessments.';
                }
            }
            foreach ($counted->groupBy(fn ($d) => Carbon::parse($d)->startOfWeek(Carbon::MONDAY)->toDateString()) as $weekStart => $dates) {
                $week = WatRuleService::gradeCountsInWeek(
                    (int) $record->section_id, (int) $grade, (int) $record->school_year_id, $weekStart, [$sibling->id],
                    $dates->map($candidate)->values()->all(),
                );
                if ($week['graded'] > WatRuleService::WEEKLY_GRADED_MAX || ($sibling->is_major && $week['major'] > WatRuleService::WEEKLY_MAJOR_MAX)) {
                    return "The week of {$weekStart} already has the maximum number of assessments.";
                }
            }
        }

        return null;
    }

    private function failIfBlocked(array $blocked): void
    {
        if ($blocked !== []) {
            throw ValidationException::withMessages([
                'assessments' => 'Not saved. Every section you handle for this subject must keep the same assessment on the same day, and '
                    .count($blocked).' section(s) cannot take this change — '.implode(' | ', $blocked),
            ]);
        }
    }
}

<?php

namespace App\Services\ClassRecord;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * "Same assessment, same day, every section": for each teacher + subject in a homeroom, the assessments dated in
 * a given week (category + date) must match those of the teacher's other homerooms for that subject.
 * The Homeroom Coordinator cannot sign a week that fails this.
 */
class WatSiblingParityService
{
    /** Weeks starting before this are legacy data and are not held to the rule. */
    public const EFFECTIVE_FROM = '2026-11-02';

    public function applies(string|Carbon $weekStart): bool
    {
        return Carbon::parse($weekStart)->toDateString() >= self::EFFECTIVE_FROM;
    }

    /**
     * Human-readable mismatches for the section-week, empty when it passes (or the week predates the rule).
     *
     * @return array<int, string>
     */
    public function gaps(int $sectionId, int $schoolYearId, string $weekStart): array
    {
        $monday = WatLockService::monday($weekStart);
        if (! $this->applies($monday)) {
            return [];
        }
        $friday = Carbon::parse($monday)->addDays(4)->toDateString();

        $mine = DB::table('class_records')
            ->where('section_id', $sectionId)->where('school_year_id', $schoolYearId)->where('status', '<>', 'archived')
            ->whereNotNull('teacher_id')->get(['id', 'teacher_id', 'subject_id', 'subject_name']);

        $out = [];
        $exempt = SiblingPlotExemption::subjectIds();
        foreach ($mine as $record) {
            if (in_array((int) $record->subject_id, $exempt, true)) {
                continue;
            }
            $family = DB::table('class_records as r')
                ->leftJoin('sections as s', 's.id', '=', 'r.section_id')
                ->where('r.teacher_id', $record->teacher_id)->where('r.subject_id', $record->subject_id)
                ->where('r.school_year_id', $schoolYearId)->where('r.status', '<>', 'archived')
                ->whereNotNull('r.section_id')
                ->where('s.sectionname', 'not like', 'SCI-%')->where('s.sectionname', 'not like', 'ELEC-%')
                ->get(['r.id', 'r.year_level_section']);
            if ($family->count() < 2) {
                continue;
            }

            $slots = DB::table('class_record_assessment_dates as d')
                ->join('class_record_assessments as a', 'a.id', '=', 'd.class_record_assessment_id')
                ->join('class_record_quarters as q', 'q.id', '=', 'a.class_record_quarter_id')
                ->join('grading_categories as c', 'c.id', '=', 'a.grading_category_id')
                ->whereIn('q.class_record_id', $family->pluck('id'))
                ->whereBetween('d.activity_date', [$monday, $friday])
                ->get(['q.class_record_id', 'q.quarter', 'c.code', 'd.activity_date', 'a.title']);

            $perRecord = $slots->groupBy('class_record_id')->map(
                fn ($rows) => $rows->mapWithKeys(fn ($r) => [$r->quarter.'|'.$r->code.'|'.substr((string) $r->activity_date, 0, 10) => $r->title])
            );

            $union = $perRecord->flatMap(fn ($slotsOfRecord) => $slotsOfRecord->keys())->unique();
            foreach ($union as $slot) {
                $missingIn = $family->filter(fn ($f) => ! ($perRecord[$f->id] ?? collect())->has($slot));
                if ($missingIn->isEmpty()) {
                    continue;
                }
                [, $code, $date] = explode('|', $slot);
                $title = $perRecord->map(fn ($s) => $s[$slot] ?? null)->filter()->first();
                $out[] = "{$record->subject_name} \"{$title}\" ({$code}) on ".Carbon::parse($date)->format('D, M d')
                    .' is missing in '.$missingIn->pluck('year_level_section')->implode(', ');
            }
        }

        return array_values(array_unique($out));
    }

    /** Per-sibling WAT state for the banner: which weeks of the teacher's other sections are signed or in revision. */
    public function siblingWeekFlags(int $sectionId, int $schoolYearId, WatLockService $lock): array
    {
        return $lock->weekFlags($sectionId, $schoolYearId);
    }
}

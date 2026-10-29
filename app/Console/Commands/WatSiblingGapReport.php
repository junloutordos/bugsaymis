<?php

namespace App\Console\Commands;

use App\Models\FacultyLoading\SchoolYear;
use App\Services\ClassRecord\SiblingPlotExemption;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Read-only. For each teacher + subject + quarter, lists dated assessments that exist in some of the
 * teacher's sections but not all of them (the "same assessment, same day, every section" rule).
 */
class WatSiblingGapReport extends Command
{
    protected $signature = 'wat:sibling-gaps {--sy= : school_year_id (default: current)} {--limit=40}';

    protected $description = 'Report same-teacher, same-subject sections whose plotted assessments differ by day (read-only)';

    public function handle(): int
    {
        $syId = (int) ($this->option('sy') ?: SchoolYear::where('is_current', true)->value('id'));

        $rows = DB::table('class_record_assessment_dates as d')
            ->join('class_record_assessments as a', 'a.id', '=', 'd.class_record_assessment_id')
            ->join('class_record_quarters as q', 'q.id', '=', 'a.class_record_quarter_id')
            ->join('class_records as r', 'r.id', '=', 'q.class_record_id')
            ->join('grading_categories as c', 'c.id', '=', 'a.grading_category_id')
            ->leftJoin('sections as s', 's.id', '=', 'r.section_id')
            ->where('r.school_year_id', $syId)
            ->where('r.status', '<>', 'archived')
            ->whereNotNull('r.section_id')
            ->where('s.sectionname', 'not like', 'SCI-%')
            ->where('s.sectionname', 'not like', 'ELEC-%')
            ->whereNotIn('r.subject_id', SiblingPlotExemption::subjectIds() ?: [0])
            ->get([
                'r.teacher_id', 'r.subject_id', 'r.subject_name', 'r.section_id', 's.sectionname',
                'q.quarter', 'c.code', 'd.activity_date', 'a.title',
            ]);

        // Teacher+subject groups that actually span 2+ sections.
        $sectionsOf = DB::table('class_records as r')
            ->leftJoin('sections as s', 's.id', '=', 'r.section_id')
            ->where('r.school_year_id', $syId)->where('r.status', '<>', 'archived')->whereNotNull('r.section_id')
            ->where('s.sectionname', 'not like', 'SCI-%')->where('s.sectionname', 'not like', 'ELEC-%')
            ->whereNotIn('r.subject_id', SiblingPlotExemption::subjectIds() ?: [0])
            ->get(['r.teacher_id', 'r.subject_id', 'r.section_id'])
            ->groupBy(fn ($r) => $r->teacher_id.'|'.$r->subject_id)
            ->map(fn ($g) => $g->pluck('section_id')->unique()->values());

        $gaps = [];
        $multiGroups = 0;
        foreach ($rows->groupBy(fn ($r) => $r->teacher_id.'|'.$r->subject_id) as $key => $group) {
            $all = $sectionsOf[$key] ?? collect();
            if ($all->count() < 2) {
                continue;
            }
            $multiGroups++;
            foreach ($group->groupBy(fn ($r) => $r->quarter.'|'.$r->code.'|'.substr((string) $r->activity_date, 0, 10)) as $slot => $hits) {
                $have = $hits->pluck('section_id')->unique();
                if ($have->count() < $all->count()) {
                    $gaps[] = [
                        'teacher' => $hits->first()->teacher_id,
                        'subject' => $hits->first()->subject_name,
                        'slot' => $slot,
                        'title' => $hits->first()->title,
                        'have' => $hits->pluck('sectionname')->unique()->implode(', '),
                        'missing' => $all->diff($have)->count(),
                    ];
                }
            }
        }

        $this->info("School year {$syId}: {$multiGroups} teacher+subject groups span 2+ sections; ".count($gaps).' day-slots have a gap.');
        $this->table(['teacher', 'subject', 'Q|cat|date', 'title', 'plotted in', 'missing #'], array_slice($gaps, 0, (int) $this->option('limit')));

        return self::SUCCESS;
    }
}

<?php

namespace App\Console\Commands;

use App\Models\ClassRecord\ClassRecord;
use App\Models\FacultyLoading\SchoolYear;
use App\Services\ClassRecord\ClassRecordQuarterGradesService;
use App\Services\SCM\ScmGradeSource;
use App\Services\SCM\ScmRules;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ScmGradeAudit extends Command
{
    protected $signature = 'scm:grade-audit
        {--school-year= : school_years.id (default: current)}
        {--subject= : Only class records whose subject name contains this text, e.g. "Mathematics 2b"}
        {--section= : Only this sections.id}
        {--record= : Only this class_records.id}
        {--quarter= : Only this quarter (1-4)}
        {--all : List every mismatch, not just those that touch a low grade}';

    protected $description = 'Read-only: compare the running grade the SCM packet computes with the class record page for every student, and list the mismatches.';

    private const TOLERANCE = 0.005;

    public function handle(ClassRecordQuarterGradesService $page, ScmGradeSource $scm): int
    {
        $syId = $this->option('school-year') ?: SchoolYear::where('is_current', true)->value('id');
        if (! $syId) {
            $this->error('No school year found.');

            return self::FAILURE;
        }
        $threshold = ScmRules::forSchoolYear((int) $syId)->get('low_grade_threshold');

        $records = ClassRecord::with('gradingOption')->where('school_year_id', $syId)->whereNull('archived_at')
            ->when($this->option('subject'), fn ($q, $v) => $q->where('subject_name', 'like', "%{$v}%"))
            ->when($this->option('section'), fn ($q, $v) => $q->where('section_id', $v))
            ->when($this->option('record'), fn ($q, $v) => $q->where('id', $v))
            ->orderBy('id')->get();

        $quarters = $this->option('quarter') ? [(int) $this->option('quarter')] : [1, 2, 3, 4];
        $counts = ['compared' => 0, 'match' => 0, 'scm_drops' => 0, 'scm_extra' => 0, 'differs' => 0, 'no_scores' => 0, 'inactive_skipped' => 0];
        $lines = [];

        foreach ($records as $record) {
            if ($record->gradingOption?->grading_mode === 'compliance') {
                continue;
            }
            $active = DB::table('class_record_students')->whereIn('class_record_quarter_id', function ($q) use ($record) {
                $q->select('id')->from('class_record_quarters')->where('class_record_id', $record->id);
            })->pluck('is_active', 'id');

            $scored = DB::table('class_record_scores')->whereIn('class_record_student_id', $active->keys())
                ->whereNotNull('score')->distinct()->pluck('class_record_student_id')->flip();

            $running = $scm->runningGrades($record, max($quarters));

            foreach ($quarters as $q) {
                foreach ($page->compute($record, $q)['students'] ?? [] as $row) {
                    $sid = $row['masterStudentId'] ?? null;
                    if (! $sid) {
                        continue;
                    }
                    if (! ($active[$row['studentId']] ?? true)) {
                        $counts['inactive_skipped']++;

                        continue;
                    }
                    if (! isset($scored[$row['studentId']])) {
                        $counts['no_scores']++;      // nothing entered: the page shows 5.00, the packet deliberately shows INC

                        continue;
                    }
                    $counts['compared']++;
                    $pageGrade = isset($row['runningGrade']) ? (float) $row['runningGrade'] : null;
                    $scmGrade = $running[$sid][$q] ?? null;

                    $kind = match (true) {
                        $pageGrade === null && $scmGrade === null => 'match',
                        $pageGrade !== null && $scmGrade === null => 'scm_drops',
                        $pageGrade === null && $scmGrade !== null => 'scm_extra',
                        abs($pageGrade - $scmGrade) <= self::TOLERANCE => 'match',
                        default => 'differs',
                    };
                    $counts[$kind]++;
                    if ($kind === 'match') {
                        continue;
                    }
                    $touchesLow = ($pageGrade !== null && $pageGrade > $threshold) || ($scmGrade !== null && $scmGrade > $threshold);
                    if (! $touchesLow && ! $this->option('all')) {
                        continue;
                    }
                    $lines[] = [
                        $record->id, $record->subject_name, $record->section_id, "Q{$q}", $sid,
                        trim(($row['familyName'] ?? '').', '.($row['givenName'] ?? '')),
                        $pageGrade ?? '—', $scmGrade ?? '—', $kind,
                    ];
                }
            }
        }

        if ($lines !== []) {
            $this->table(['Record', 'Subject', 'Section', 'Qtr', 'Student', 'Name', 'Page', 'SCM', 'Result'], $lines);
        }
        $this->info(sprintf(
            '%d records, %d student-quarters compared: %d match, %d SCM missing a page grade, %d SCM has a grade the page lacks, %d differ; skipped %d with no scores entered (INC by design) and %d inactive roster rows. Low-grade threshold: > %.2f.',
            $records->count(), $counts['compared'], $counts['match'], $counts['scm_drops'], $counts['scm_extra'], $counts['differs'], $counts['no_scores'], $counts['inactive_skipped'], $threshold,
        ));

        return self::SUCCESS;
    }
}

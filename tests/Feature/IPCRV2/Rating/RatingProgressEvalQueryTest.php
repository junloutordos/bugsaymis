<?php

namespace Tests\Feature\IPCRV2\Rating;

use App\Models\EmployeeFunction;
use App\Models\IPCRRatingPeriod;
use App\Models\IPCRV2\IpcrV2Record;
use App\Models\TeacherEvaluation\Result;
use App\Services\IPCRV2\Rating\RatingProgress;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\CreatesTeacherEvaluationFixtures;
use Tests\TestCase;

/** Rows scored by the student evaluation must not each look the results up. */
class RatingProgressEvalQueryTest extends TestCase
{
    use CreatesTeacherEvaluationFixtures;
    use RefreshDatabase;

    private IPCRRatingPeriod $ratingPeriod;
    private int $n = 0;

    private function teacherIpcr(int $evaluationPeriodId): void
    {
        $teacher = $this->teacher();
        $subject = $this->subject('Subject '.(++$this->n));
        $load = $this->teach($teacher, $subject, $this->section());
        $record = IpcrV2Record::create(['user_id' => $teacher->id, 'rating_period_id' => $this->ratingPeriod->id, 'status' => 'Submitted for Rating', 'rating_rules_version' => 2]);
        $function = EmployeeFunction::create([
            'user_id' => $teacher->id, 'function_type' => 'core', 'source_type' => 'load_assignment',
            'load_assignment_id' => $load->id, 'label' => 'Subject', 'academic_term_id' => $this->term()->id,
        ]);
        $record->coreItems()->create([
            'employee_function_id' => $function->id, 'label' => 'Subject', 'weight_percent' => 100, 'rater_id' => $teacher->id,
            'success_indicator' => 'Teaching Performance Evaluation Tool by Students', 'efficiency_rating' => 5, 'timeliness_rating' => 5, 'row_average' => 5,
        ]);
        Result::create([
            'period_id' => $evaluationPeriodId, 'teacher_id' => $teacher->id, 'subject_id' => $subject->id, 'grade_level' => 10,
            'respondent_count' => 20, 'enrolled_count' => 20, 'gwa' => 4.5, 'item_scores' => [], 'section_scores' => [], 'section_breakdown' => [],
        ]);
    }

    public function test_student_evaluation_rows_do_not_add_queries_per_row(): void
    {
        $this->ratingPeriod = IPCRRatingPeriod::create(['label' => 'x', 'year' => 2026, 'semester' => 1, 'status' => 'open']);
        $evaluation = $this->period('finalized')->id;
        $this->teacherIpcr($evaluation);
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $summary = app(RatingProgress::class)->summary(null, $this->ratingPeriod->id);
            DB::disableQueryLog();
            // The live evaluation result still counts the row as rated.
            $this->assertSame($summary['divisions'][0]['rows'], $summary['divisions'][0]['done']);

            return count(DB::getQueryLog());
        };
        $count();
        $before = $count();
        foreach (range(1, 3) as $i) {
            $this->teacherIpcr($evaluation);
        }

        $this->assertSame($before, $count());
    }
}

<?php

namespace Tests\Feature\IPCRV2;

use App\Models\EmployeeFunction;
use App\Models\IPCRRatingPeriod;
use App\Models\IPCRV2\IpcrV2CoreItem;
use App\Models\IPCRV2\IpcrV2Record;
use App\Models\TeacherEvaluation\Result;
use App\Services\IPCRV2\IpcrV2StudentEvalService;
use App\Services\IPCRV2\IpcrV2WorkflowService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesTeacherEvaluationFixtures;
use Tests\TestCase;

class IpcrV2StudentEvalFreezeTest extends TestCase
{
    use RefreshDatabase, CreatesTeacherEvaluationFixtures;

    private const BY_STUDENTS = 'Satisfactory rating of teaching performance measured through the Teaching Performance Evaluation Tool by Students';
    private const BY_SUPERVISOR = 'Satisfactory rating of teaching performance measured through the Teaching Performance Evaluation Tool by Supervisor';

    /** @return array{0:IpcrV2Record, 1:IpcrV2CoreItem, 2:IpcrV2CoreItem, 3:Result} students row, supervisor row, result */
    private function ratedFixture(string $status): array
    {
        $teacher = $this->teacher();
        $subject = $this->subject();
        $load = $this->teach($teacher, $subject, $this->section());
        $period = IPCRRatingPeriod::create(['label' => 'Jan-Jun 2026', 'year' => 2026, 'semester' => 1, 'status' => 'open']);
        $record = IpcrV2Record::create(['user_id' => $teacher->id, 'rating_period_id' => $period->id, 'status' => $status]);
        $function = EmployeeFunction::create([
            'user_id' => $teacher->id, 'function_type' => 'core', 'source_type' => 'load_assignment',
            'load_assignment_id' => $load->id, 'label' => 'Subject', 'academic_term_id' => $this->term()->id,
        ]);
        $students = IpcrV2CoreItem::create(['ipcr_v2_id' => $record->id, 'employee_function_id' => $function->id, 'label' => 'S', 'success_indicator' => self::BY_STUDENTS]);
        $supervisor = IpcrV2CoreItem::create(['ipcr_v2_id' => $record->id, 'employee_function_id' => $function->id, 'label' => 'S', 'success_indicator' => self::BY_SUPERVISOR]);
        $result = Result::create([
            'period_id' => $this->period('finalized')->id, 'teacher_id' => $teacher->id, 'subject_id' => $subject->id, 'grade_level' => 10,
            'respondent_count' => 20, 'enrolled_count' => 20, 'gwa' => 4.0, 'item_scores' => [], 'section_scores' => [], 'section_breakdown' => [],
        ]);

        return [$record, $students, $supervisor, $result];
    }

    public function test_freezes_on_rated_and_ignores_supervisor_row(): void
    {
        [$record, $students, $supervisor] = $this->ratedFixture(IpcrV2WorkflowService::STATUS_FOR_RATING);

        app(IpcrV2WorkflowService::class)->transition($record, IpcrV2WorkflowService::STATUS_RATED);

        $this->assertSame('4.00', $students->fresh()->student_eval_q);
        $this->assertNull($supervisor->fresh()->student_eval_q);
    }

    public function test_refinalize_after_rated_does_not_change_value(): void
    {
        [$record, $students, , $result] = $this->ratedFixture(IpcrV2WorkflowService::STATUS_FOR_RATING);
        app(IpcrV2WorkflowService::class)->transition($record, IpcrV2WorkflowService::STATUS_RATED);

        $result->update(['gwa' => 2.0]);

        $this->assertSame(4.0, app(IpcrV2StudentEvalService::class)->resolve($students->fresh()));
    }

    public function test_clears_when_returned_to_targets_approved(): void
    {
        [$record, $students, , $result] = $this->ratedFixture(IpcrV2WorkflowService::STATUS_FOR_RATING);
        $svc = app(IpcrV2WorkflowService::class);
        $svc->transition($record, IpcrV2WorkflowService::STATUS_RATED);

        $svc->transition($record->fresh(), IpcrV2WorkflowService::STATUS_TARGETS_APPROVED);
        $this->assertNull($students->fresh()->student_eval_q);

        $result->update(['gwa' => 3.0]);
        $this->assertSame(3.0, app(IpcrV2StudentEvalService::class)->resolve($students->fresh()));
    }

    public function test_result_finalized_after_rating_does_not_appear_when_none_existed_at_rating(): void
    {
        [$record, $students, , $result] = $this->ratedFixture(IpcrV2WorkflowService::STATUS_FOR_RATING);
        $result->delete();
        app(IpcrV2WorkflowService::class)->transition($record, IpcrV2WorkflowService::STATUS_RATED);
        $this->assertNull(app(IpcrV2StudentEvalService::class)->resolve($students->fresh()));

        Result::create([
            'period_id' => $result->period_id, 'teacher_id' => $result->teacher_id, 'subject_id' => $result->subject_id, 'grade_level' => 10,
            'respondent_count' => 20, 'enrolled_count' => 20, 'gwa' => 5.0, 'item_scores' => [], 'section_scores' => [], 'section_breakdown' => [],
        ]);

        $this->assertNull(app(IpcrV2StudentEvalService::class)->resolve($students->fresh()));
    }
}

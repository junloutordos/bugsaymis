<?php

namespace Tests\Feature\IPCRV2;

use App\Models\EmployeeFunction;
use App\Models\IPCRRatingPeriod;
use App\Models\IPCRV2\IpcrV2CoreItem;
use App\Models\IPCRV2\IpcrV2Record;
use App\Models\TeacherEvaluation\Result;
use App\Services\IPCRV2\IpcrV2StudentEvalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesTeacherEvaluationFixtures;
use Tests\TestCase;

class IpcrV2StudentEvalServiceTest extends TestCase
{
    use RefreshDatabase, CreatesTeacherEvaluationFixtures;

    public const BY_STUDENTS = 'Satisfactory rating of teaching performance measured through the Teaching Performance Evaluation Tool by Students';
    public const BY_SUPERVISOR = 'Satisfactory rating of teaching performance measured through the Teaching Performance Evaluation Tool by Supervisor';

    private int $n = 0;

    /** @return array{0:IpcrV2CoreItem, 1:\App\Models\User, 2:\App\Models\FacultyLoading\Subject} */
    private function itemFor(string $status = 'Targets Approved', string $indicator = self::BY_STUDENTS): array
    {
        $teacher = $this->teacher();
        $subject = $this->subject('Subject '.(++$this->n));
        $load = $this->teach($teacher, $subject, $this->section());
        $period = IPCRRatingPeriod::create(['label' => 'Jan-Jun 2026', 'year' => 2026, 'semester' => 1, 'status' => 'open']);
        $record = IpcrV2Record::create(['user_id' => $teacher->id, 'rating_period_id' => $period->id, 'status' => $status]);
        $function = EmployeeFunction::create([
            'user_id' => $teacher->id, 'function_type' => 'core', 'source_type' => 'load_assignment',
            'load_assignment_id' => $load->id, 'label' => 'Subject', 'academic_term_id' => $this->term()->id,
        ]);
        $item = IpcrV2CoreItem::create([
            'ipcr_v2_id' => $record->id, 'employee_function_id' => $function->id, 'label' => 'Subject',
            'success_indicator' => $indicator,
        ]);

        return [$item, $teacher, $subject];
    }

    private function makeResult(int $periodId, int $teacherId, int $subjectId, int $grade, float $gwa, int $respondents): void
    {
        Result::create([
            'period_id' => $periodId, 'teacher_id' => $teacherId, 'subject_id' => $subjectId, 'grade_level' => $grade,
            'respondent_count' => $respondents, 'enrolled_count' => $respondents, 'gwa' => $gwa,
            'item_scores' => [], 'section_scores' => [], 'section_breakdown' => [],
        ]);
    }

    public function test_matches_only_by_students_indicator(): void
    {
        $svc = app(IpcrV2StudentEvalService::class);
        [$students] = $this->itemFor();
        [$supervisor] = $this->itemFor('Targets Approved', self::BY_SUPERVISOR);

        $this->assertTrue($svc->isStudentEvalRow($students));
        $this->assertFalse($svc->isStudentEvalRow($supervisor));
        $students->success_indicator = null;
        $this->assertFalse($svc->isStudentEvalRow($students));
    }

    public function test_hidden_before_targets_approved(): void
    {
        $svc = app(IpcrV2StudentEvalService::class);
        foreach (['New Target', 'For Review', 'Returned for Revision'] as $status) {
            [$item, $teacher, $subject] = $this->itemFor($status);
            $period = $this->period('finalized');
            $this->makeResult($period->id, $teacher->id, $subject->id, 10, 4.5, 20);

            $this->assertFalse($svc->isVisibleStatus($status));
            $this->assertNull($svc->resolve($item), $status);
        }
        $this->assertTrue($svc->isVisibleStatus('Targets Approved'));
        $this->assertTrue($svc->isVisibleStatus('Rated & For PMT Review'));
    }

    public function test_live_value_from_finalized_period_only(): void
    {
        $svc = app(IpcrV2StudentEvalService::class);
        [$item, $teacher, $subject] = $this->itemFor();
        $open = $this->period('open');
        $this->makeResult($open->id, $teacher->id, $subject->id, 10, 3.0, 20);
        $this->assertNull($svc->resolve($item));

        $open->update(['status' => 'finalized']);
        $this->assertSame(3.0, $svc->resolve($item));
    }

    public function test_respondent_weighted_across_grade_levels(): void
    {
        [$item, $teacher, $subject] = $this->itemFor();
        $period = $this->period('finalized');
        $this->makeResult($period->id, $teacher->id, $subject->id, 10, 4.0, 10);
        $this->makeResult($period->id, $teacher->id, $subject->id, 11, 3.0, 30);

        $this->assertSame(3.25, app(IpcrV2StudentEvalService::class)->resolve($item));
    }

    public function test_frozen_value_wins_over_live(): void
    {
        [$item, $teacher, $subject] = $this->itemFor();
        $period = $this->period('finalized');
        $this->makeResult($period->id, $teacher->id, $subject->id, 10, 4.0, 10);
        $item->update(['student_eval_q' => 2.5]);

        $this->assertSame(2.5, app(IpcrV2StudentEvalService::class)->resolve($item->fresh()));
    }

    public function test_missing_result_returns_null(): void
    {
        [$item] = $this->itemFor();
        $this->period('finalized');

        $this->assertNull(app(IpcrV2StudentEvalService::class)->resolve($item));
    }
}

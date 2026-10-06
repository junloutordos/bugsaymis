<?php

namespace Tests\Feature\TeacherEvaluation;

use App\Models\TeacherEvaluation\Period;
use App\Models\TeacherEvaluation\Task;
use App\Services\TeacherEvaluation\MonitoringService;
use App\Services\TeacherEvaluation\PeriodService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesReportViewers;
use Tests\Support\CreatesTeacherEvaluationFixtures;
use Tests\TestCase;

class MonitoringTest extends TestCase
{
    use RefreshDatabase, CreatesTeacherEvaluationFixtures, CreatesReportViewers;

    private Period $period;
    private array $students;

    protected function setUp(): void
    {
        parent::setUp();
        $section = $this->section('Emerald');
        $this->students = $this->enroll($section, 3);
        $this->teach($this->teacher('Mary Ann Ganzon'), $this->subject('STEM Research 1'), $section);
        $this->teach($this->teacher('Darrell Abando'), $this->subject('Biology 1'), $section);
        $svc = app(PeriodService::class);
        $this->period = $svc->create(['academic_term_id' => $this->term()->id, 'form_id' => $this->form()->id, 'name' => 'Sem 2']);
        $svc->open($this->period, $this->employee());
    }

    public function test_overview_counts_statuses_by_grade_and_by_day(): void
    {
        Task::where('student_id', $this->students[0])->update(['status' => 'submitted', 'submitted_on' => '2026-03-09']);
        Task::where('student_id', $this->students[1])->where('subject_id', '>', 0)->limit(1)->update(['status' => 'excused', 'excuse_reason' => 'Absent']);

        $o = app(MonitoringService::class)->overview($this->period);

        $this->assertSame(6, array_sum($o['counts']));
        $this->assertSame(2, (int) $o['counts']['submitted']);
        $this->assertSame([['grade_level' => 10, 'total' => 6, 'done' => 3]], $o['by_grade']);
        $this->assertSame([['day' => '2026-03-09', 'count' => 2]], $o['by_day']);
    }

    public function test_matrix_has_one_row_per_teacher_subject_section(): void
    {
        Task::where('student_id', $this->students[0])->update(['status' => 'submitted', 'submitted_on' => '2026-03-09']);

        $rows = collect(app(MonitoringService::class)->matrix($this->period));

        $this->assertCount(2, $rows);
        $row = $rows->firstWhere('teacher', 'Mary Ann Ganzon');
        $this->assertSame(3, $row['total']);
        $this->assertSame(1, $row['submitted']);
        $this->assertSame(2, $row['pending']);
        $this->assertSame('Emerald', $row['section']);
    }

    public function test_pending_students_lists_only_students_with_open_tasks_grouped_by_student(): void
    {
        Task::where('student_id', $this->students[0])->update(['status' => 'submitted', 'submitted_on' => '2026-03-09']);

        $pending = collect(app(MonitoringService::class)->pendingStudents($this->period));

        $this->assertCount(2, $pending);
        $this->assertNotContains($this->students[0], $pending->pluck('student_id')->all());
        $this->assertCount(2, $pending->first()['tasks']);
        $this->assertSame('Emerald', $pending->first()['section']);
    }

    public function test_excuse_requires_a_reason_and_cannot_touch_submitted_tasks(): void
    {
        $svc = app(MonitoringService::class);
        $task = Task::where('student_id', $this->students[0])->first();

        $svc->excuse($task, 'Absent during the session');
        $this->assertSame('excused', $task->fresh()->status);

        $svc->unexcuse($task->fresh());
        $this->assertSame('pending', $task->fresh()->status);

        try {
            $svc->excuse($task->fresh(), '   ');
            $this->fail('blank reason should be rejected');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('reason', $e->getMessage());
        }

        $task->update(['status' => 'submitted']);
        $this->expectException(\DomainException::class);
        $svc->excuse($task->fresh(), 'Too late');
    }

    public function test_excuse_student_excuses_all_their_open_tasks(): void
    {
        $count = app(MonitoringService::class)->excuseStudent($this->period, $this->students[1], 'Withdrew mid-period');

        $this->assertSame(2, $count);
        $this->assertSame(2, Task::where('student_id', $this->students[1])->where('status', 'excused')->count());
    }

    public function test_excuse_is_blocked_once_the_period_is_finalized(): void
    {
        $this->period->update(['status' => 'finalized']);

        $this->expectException(\DomainException::class);
        app(MonitoringService::class)->excuse(Task::first(), 'Late excuse');
    }

    public function test_monitoring_endpoint_requires_the_manage_permission(): void
    {
        $this->actingAs($this->viewerWith([]))->getJson(route('cid.teacher-evaluations.monitoring', $this->period))->assertForbidden();

        $this->actingAs($this->viewerWith(['cid.teacher-eval.manage']))
            ->getJson(route('cid.teacher-evaluations.monitoring', $this->period))
            ->assertOk()->assertJsonStructure(['overview' => ['counts', 'by_grade', 'by_day'], 'matrix', 'pending', 'empty_assignments']);
    }

    public function test_task_must_belong_to_the_period_in_the_url(): void
    {
        $other = $this->period();
        $task = Task::first();

        $this->actingAs($this->viewerWith(['cid.teacher-eval.manage']))
            ->postJson(route('cid.teacher-evaluations.tasks.excuse', [$other, $task]), ['reason' => 'x'])
            ->assertNotFound();
    }
}

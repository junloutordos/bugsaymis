<?php

namespace Tests\Feature\TeacherEvaluation;

use App\Models\TeacherEvaluation\Form;
use App\Models\TeacherEvaluation\Task;
use App\Services\TeacherEvaluation\IncompleteTasksException;
use App\Services\TeacherEvaluation\PeriodService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesReportViewers;
use Tests\Support\CreatesTeacherEvaluationFixtures;
use Tests\TestCase;

class PeriodLifecycleTest extends TestCase
{
    use RefreshDatabase, CreatesTeacherEvaluationFixtures, CreatesReportViewers;

    private function seedClass(): void
    {
        $section = $this->section();
        $this->enroll($section, 2);
        $this->teach($this->teacher(), $this->subject(), $section);
    }

    public function test_open_generates_tasks_and_marks_the_period_open(): void
    {
        $this->seedClass();
        $by = $this->employee();
        $period = app(PeriodService::class)->create([
            'academic_term_id' => $this->term()->id, 'form_id' => $this->form()->id, 'name' => 'Sem 2',
        ]);

        app(PeriodService::class)->open($period, $by);

        $this->assertSame('open', $period->fresh()->status);
        $this->assertSame($by->id, (int) $period->fresh()->opened_by);
        $this->assertSame(2, Task::where('period_id', $period->id)->count());
    }

    public function test_a_draft_form_cannot_be_used_for_a_period(): void
    {
        $draft = Form::create(['code' => 'X', 'version' => 'v1', 'status' => 'draft']);

        $this->expectException(\DomainException::class);
        app(PeriodService::class)->create(['academic_term_id' => $this->term()->id, 'form_id' => $draft->id, 'name' => 'Bad']);
    }

    public function test_only_one_period_can_be_open_at_a_time(): void
    {
        $by = $this->employee();
        $svc = app(PeriodService::class);
        $a = $svc->create(['academic_term_id' => $this->term()->id, 'form_id' => $this->form()->id, 'name' => 'A']);
        $b = $svc->create(['academic_term_id' => $this->term()->id, 'form_id' => $this->form()->id, 'name' => 'B']);
        $svc->open($a, $by);

        $this->expectException(\DomainException::class);
        $svc->open($b, $by);
    }

    public function test_close_is_gated_by_incomplete_tasks_unless_forced(): void
    {
        $this->seedClass();
        $by = $this->employee();
        $svc = app(PeriodService::class);
        $period = $svc->create(['academic_term_id' => $this->term()->id, 'form_id' => $this->form()->id, 'name' => 'Sem 2']);
        $svc->open($period, $by);

        try {
            $svc->close($period, $by);
            $this->fail('close() should have thrown');
        } catch (IncompleteTasksException $e) {
            $this->assertSame(2, $e->incomplete);
        }
        $this->assertSame('open', $period->fresh()->status);

        $svc->close($period, $by, force: true);
        $this->assertSame('closed', $period->fresh()->status);
    }

    public function test_close_succeeds_when_every_task_is_submitted_or_excused(): void
    {
        $this->seedClass();
        $by = $this->employee();
        $svc = app(PeriodService::class);
        $period = $svc->create(['academic_term_id' => $this->term()->id, 'form_id' => $this->form()->id, 'name' => 'Sem 2']);
        $svc->open($period, $by);
        $tasks = Task::where('period_id', $period->id)->get();
        $tasks[0]->update(['status' => 'submitted']);
        $tasks[1]->update(['status' => 'excused', 'excuse_reason' => 'Absent']);

        $svc->close($period, $by);

        $this->assertSame('closed', $period->fresh()->status);
    }

    public function test_closed_period_can_be_reopened(): void
    {
        $by = $this->employee();
        $svc = app(PeriodService::class);
        $period = $svc->create(['academic_term_id' => $this->term()->id, 'form_id' => $this->form()->id, 'name' => 'Sem 2']);
        $svc->open($period, $by);
        $svc->close($period, $by);

        $svc->reopen($period, $by);

        $this->assertSame('open', $period->fresh()->status);
    }

    public function test_manage_permission_is_required_for_the_endpoints(): void
    {
        $period = $this->period();
        $nobody = $this->viewerWith([]);
        $cid = $this->viewerWith(['cid.teacher-eval.manage']);

        $this->actingAs($nobody)->post(route('cid.teacher-evaluations.open', $period))->assertForbidden();
        $this->actingAs($cid)->postJson(route('cid.teacher-evaluations.open', $period))->assertOk()->assertJson(['ok' => true]);
        $this->assertSame('open', $period->fresh()->status);
    }

    public function test_close_endpoint_reports_the_incomplete_count(): void
    {
        $this->seedClass();
        $period = $this->period();
        $cid = $this->viewerWith(['cid.teacher-eval.manage']);
        $this->actingAs($cid)->postJson(route('cid.teacher-evaluations.open', $period))->assertOk();

        $this->actingAs($cid)->postJson(route('cid.teacher-evaluations.close', $period))
            ->assertStatus(422)->assertJson(['incomplete' => 2]);
        $this->actingAs($cid)->postJson(route('cid.teacher-evaluations.close', $period), ['force' => true])->assertOk();
    }

    public function test_finalize_clears_unsubmitted_drafts(): void
    {
        $this->seedClass();
        $by = $this->employee();
        $svc = app(PeriodService::class);
        $period = $svc->create(['academic_term_id' => $this->term()->id, 'form_id' => $this->form()->id, 'name' => 'Sem 2']);
        $svc->open($period, $by);
        $task = Task::where('period_id', $period->id)->first();
        $task->update(['status' => 'in_progress', 'draft' => ['answers' => [1 => 5], 'strengths' => 'half-written']]);
        $svc->close($period, $by, force: true);
        $this->assertNotNull($task->fresh()->draft); // still there for make-up sessions

        $svc->finalize($period, $by);

        $this->assertNull($task->fresh()->draft);
    }
}

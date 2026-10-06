<?php

namespace Tests\Feature\TeacherEvaluation;

use App\Models\TeacherEvaluation\ImprovementPlan;
use App\Models\TeacherEvaluation\PlanAction;
use App\Services\TeacherEvaluation\PlanForbiddenException;
use App\Services\TeacherEvaluation\PlanService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesReportViewers;
use Tests\Support\CreatesTeacherEvaluationFixtures;
use Tests\TestCase;

class PlanProgressTest extends TestCase
{
    use RefreshDatabase, CreatesTeacherEvaluationFixtures, CreatesReportViewers;

    private ImprovementPlan $plan;
    private PlanAction $action;
    private $teacher;
    private $other;
    private $auh;

    protected function setUp(): void
    {
        parent::setUp();
        [, [$this->teacher, $this->other], $this->auh] = $this->releasedTeachers(['Mary Ann Ganzon', 'Darrell Abando']);
        $this->plan = ImprovementPlan::where('teacher_id', $this->teacher->id)->first();
        $this->plan->update(['status' => 'approved']);
        $this->action = $this->plan->actions()->create(['focus' => 'Mastery', 'action' => 'Read two papers', 'due_date' => '2026-11-01']);
    }

    public function test_teacher_and_auh_can_record_progress_and_done_stamps_completion(): void
    {
        $svc = app(PlanService::class);

        $svc->updateProgress($this->plan, $this->teacher, $this->action->id, 'in_progress', '  Started reading  ');
        $this->assertSame('in_progress', $this->action->fresh()->status);
        $this->assertSame('Started reading', $this->action->fresh()->progress_note);
        $this->assertNull($this->action->fresh()->completed_at);

        $svc->updateProgress($this->plan, $this->auh, $this->action->id, 'done', null);
        $this->assertSame('done', $this->action->fresh()->status);
        $this->assertNotNull($this->action->fresh()->completed_at);
        $this->assertSame('Started reading', $this->action->fresh()->progress_note); // untouched when null

        $svc->updateProgress($this->plan, $this->auh, $this->action->id, 'in_progress', '');
        $this->assertNull($this->action->fresh()->completed_at);
        $this->assertNull($this->action->fresh()->progress_note); // blank clears
    }

    public function test_a_manage_user_may_update_but_another_teacher_may_not(): void
    {
        $svc = app(PlanService::class);
        $cid = $this->userWithRole('CID Secretary', ['cid.teacher-eval.manage']);

        $svc->updateProgress($this->plan, $cid, $this->action->id, 'done', null);
        $this->assertSame('done', $this->action->fresh()->status);

        $this->expectException(PlanForbiddenException::class);
        $svc->updateProgress($this->plan, $this->other, $this->action->id, 'pending', null);
    }

    public function test_progress_needs_an_approved_plan_a_known_status_and_an_action_of_this_plan(): void
    {
        $svc = app(PlanService::class);

        try {
            $svc->updateProgress($this->plan, $this->auh, $this->action->id, 'bogus', null);
            $this->fail('unknown status');
        } catch (\DomainException $e) {
            $this->assertNotInstanceOf(PlanForbiddenException::class, $e);
        }

        $foreign = ImprovementPlan::where('teacher_id', $this->other->id)->first()->actions()->create(['focus' => 'x', 'action' => 'y']);
        try {
            $svc->updateProgress($this->plan, $this->auh, $foreign->id, 'done', null);
            $this->fail('action of another plan');
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
            $this->addToAssertionCount(1);
        }

        $this->plan->update(['status' => 'draft']);
        $this->expectException(\DomainException::class);
        $svc->updateProgress($this->plan->fresh(), $this->auh, $this->action->id, 'done', null);
    }
}

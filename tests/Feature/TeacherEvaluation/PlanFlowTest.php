<?php

namespace Tests\Feature\TeacherEvaluation;

use App\Mail\TeacherEvaluationPlanApprovedMail;
use App\Models\TeacherEvaluation\ImprovementPlan;
use App\Models\TeacherEvaluation\Item;
use App\Models\TeacherEvaluation\Section;
use App\Models\TeacherEvaluation\Task;
use App\Services\TeacherEvaluation\PeriodService;
use App\Services\TeacherEvaluation\PlanForbiddenException;
use App\Services\TeacherEvaluation\PlanService;
use App\Services\TeacherEvaluation\StudentEvaluationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Support\CreatesReportViewers;
use Tests\Support\CreatesTeacherEvaluationFixtures;
use Tests\TestCase;

class PlanFlowTest extends TestCase
{
    use RefreshDatabase, CreatesTeacherEvaluationFixtures, CreatesReportViewers;

    private $period;
    private $teacher;
    private $other;
    private $auh;
    private $otherAuh;
    private $chief;
    private $admin;
    private ImprovementPlan $plan;
    private PlanService $svc;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        [$this->period, [$this->teacher, $this->other], $this->auh] = $this->releasedTeachers(['Mary Ann Ganzon', 'Darrell Abando']);
        $this->otherAuh = $this->userWithRole('AUH', ['cid.teacher-eval.plan']);
        $this->chief = $this->userWithRole('CID Chief', ['cid.teacher-eval.manage']);
        $this->admin = $this->userWithRole('Administrator');
        $this->plan = ImprovementPlan::where('teacher_id', $this->teacher->id)->first();
        $this->svc = app(PlanService::class);
    }

    private function action(): array
    {
        return ['focus' => 'Presentation of lessons', 'action' => 'Add icebreakers to Research 1', 'timeline' => '2 weeks', 'due_date' => '2026-11-15'];
    }

    private function forbidden(callable $fn): void
    {
        try {
            $fn();
            $this->fail('expected PlanForbiddenException');
        } catch (PlanForbiddenException) {
            $this->addToAssertionCount(1);
        }
    }

    private function toStage(string $stage): void
    {
        $this->svc->addAction($this->plan, $this->auh, $this->action());
        foreach (['awaiting_teacher' => fn () => $this->svc->send($this->plan->fresh(), $this->auh),
                  'awaiting_auh' => fn () => $this->svc->agree($this->plan->fresh(), $this->teacher),
                  'awaiting_chief' => fn () => $this->svc->confirm($this->plan->fresh(), $this->auh),
                  'approved' => fn () => $this->svc->approve($this->plan->fresh(), $this->chief)] as $reached => $step) {
            if ($this->plan->fresh()->status === $stage) {
                break;
            }
            $step();
        }
    }

    public function test_happy_path_walks_the_three_sign_offs_and_notifies_the_right_people(): void
    {
        $this->svc->addAction($this->plan, $this->auh, $this->action());

        $this->svc->send($this->plan->fresh(), $this->auh);
        $this->assertSame('awaiting_teacher', $this->plan->fresh()->status);
        $this->assertSame(1, $this->teacher->notifications()->count());

        $this->svc->agree($this->plan->fresh(), $this->teacher);
        $this->assertSame('awaiting_auh', $this->plan->fresh()->status);
        $this->assertNotNull($this->plan->fresh()->teacher_agreed_at);
        $this->assertSame(1, $this->auh->notifications()->count());

        $this->svc->confirm($this->plan->fresh(), $this->auh);
        $this->assertSame('awaiting_chief', $this->plan->fresh()->status);
        $this->assertSame($this->auh->id, (int) $this->plan->fresh()->auh_confirmed_by);
        $this->assertSame(1, $this->chief->notifications()->count());

        $this->svc->approve($this->plan->fresh(), $this->chief);
        $plan = $this->plan->fresh();
        $this->assertSame('approved', $plan->status);
        $this->assertSame($this->chief->id, (int) $plan->chief_approved_by);
        $this->assertSame(2, $this->teacher->notifications()->count());
        $this->assertSame(2, $this->auh->notifications()->count());
        Mail::assertSent(TeacherEvaluationPlanApprovedMail::class, 2);
    }

    public function test_send_requires_at_least_one_action(): void
    {
        $this->expectException(\DomainException::class);
        $this->svc->send($this->plan, $this->auh);
    }

    public function test_each_transition_rejects_the_wrong_role(): void
    {
        $this->svc->addAction($this->plan, $this->auh, $this->action());

        // draft: only the plan's AUH authors/sends
        $this->forbidden(fn () => $this->svc->send($this->plan, $this->teacher));
        $this->forbidden(fn () => $this->svc->send($this->plan, $this->otherAuh));
        $this->forbidden(fn () => $this->svc->send($this->plan, $this->chief));
        $this->forbidden(fn () => $this->svc->addAction($this->plan, $this->chief, $this->action()));
        $this->svc->send($this->plan->fresh(), $this->auh);

        // awaiting_teacher: only that teacher agrees
        $this->forbidden(fn () => $this->svc->agree($this->plan->fresh(), $this->auh));
        $this->forbidden(fn () => $this->svc->agree($this->plan->fresh(), $this->other));
        $this->svc->agree($this->plan->fresh(), $this->teacher);

        // awaiting_auh: only the AUH confirms
        $this->forbidden(fn () => $this->svc->confirm($this->plan->fresh(), $this->teacher));
        $this->forbidden(fn () => $this->svc->confirm($this->plan->fresh(), $this->otherAuh));
        $this->svc->confirm($this->plan->fresh(), $this->auh);

        // awaiting_chief: only a chief/administrator approves
        $this->forbidden(fn () => $this->svc->approve($this->plan->fresh(), $this->auh));
        $this->forbidden(fn () => $this->svc->approve($this->plan->fresh(), $this->teacher));
        $this->svc->approve($this->plan->fresh(), $this->chief);
        $this->assertSame('approved', $this->plan->fresh()->status);
    }

    public function test_out_of_order_transitions_are_rejected_and_nothing_is_approved_twice(): void
    {
        $this->svc->addAction($this->plan, $this->auh, $this->action());

        foreach ([
            fn () => $this->svc->agree($this->plan->fresh(), $this->teacher),   // still draft
            fn () => $this->svc->confirm($this->plan->fresh(), $this->auh),
            fn () => $this->svc->approve($this->plan->fresh(), $this->chief),
            fn () => $this->svc->complete($this->plan->fresh(), $this->auh),
        ] as $step) {
            try {
                $step();
                $this->fail('out-of-order step should throw');
            } catch (\DomainException $e) {
                $this->assertNotInstanceOf(PlanForbiddenException::class, $e);
            }
        }

        $this->toStage('approved');
        $this->expectException(\DomainException::class);
        $this->svc->approve($this->plan->fresh(), $this->chief); // already approved
    }

    public function test_return_requires_a_note_clears_sign_offs_and_only_the_waiting_party_may_return(): void
    {
        $this->toStage('awaiting_chief');

        $this->forbidden(fn () => $this->svc->returnToDraft($this->plan->fresh(), $this->teacher, 'No'));
        try {
            $this->svc->returnToDraft($this->plan->fresh(), $this->chief, '   ');
            $this->fail('a note is required');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('note', $e->getMessage());
        }

        $this->svc->returnToDraft($this->plan->fresh(), $this->chief, 'Add measurable targets');

        $plan = $this->plan->fresh();
        $this->assertSame('draft', $plan->status);
        $this->assertSame('Add measurable targets', $plan->return_note);
        $this->assertNull($plan->teacher_agreed_at);
        $this->assertNull($plan->auh_confirmed_at);
        $this->assertSame(2, $this->auh->notifications()->count()); // 'teacher agreed' + 'returned to draft'
    }

    public function test_actions_are_editable_only_in_draft_and_by_the_auh(): void
    {
        $action = $this->svc->addAction($this->plan, $this->auh, $this->action());

        $this->svc->updateAction($this->plan, $this->auh, $action->id, ['focus' => 'Mastery', 'action' => 'Read two papers', 'due_date' => '2026-12-01']);
        $this->assertSame('Mastery', $action->fresh()->focus);
        $this->forbidden(fn () => $this->svc->updateAction($this->plan, $this->teacher, $action->id, ['focus' => 'x', 'action' => 'y']));
        $this->forbidden(fn () => $this->svc->removeAction($this->plan, $this->otherAuh, $action->id));

        $this->toStage('awaiting_teacher');
        $this->expectException(\DomainException::class);
        $this->svc->updateAction($this->plan->fresh(), $this->auh, $action->id, ['focus' => 'Late', 'action' => 'edit']);
    }

    public function test_action_input_is_validated(): void
    {
        foreach ([['focus' => '', 'action' => 'x'], ['focus' => 'x', 'action' => '  '], ['focus' => 'x', 'action' => 'y', 'due_date' => 'not-a-date']] as $bad) {
            try {
                $this->svc->addAction($this->plan, $this->auh, $bad);
                $this->fail('bad action input should throw');
            } catch (\DomainException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_when_the_teacher_heads_their_unit_the_chief_acts_as_auh_but_a_second_approver_is_needed(): void
    {
        $this->plan->update(['auh_id' => null]);

        $this->svc->addAction($this->plan, $this->chief, $this->action());
        $this->svc->send($this->plan->fresh(), $this->chief);
        $this->svc->agree($this->plan->fresh(), $this->teacher);
        $this->svc->confirm($this->plan->fresh(), $this->chief);

        $this->forbidden(fn () => $this->svc->approve($this->plan->fresh(), $this->chief)); // confirmed it herself
        $this->svc->approve($this->plan->fresh(), $this->admin);
        $this->assertSame('approved', $this->plan->fresh()->status);
    }

    public function test_a_chief_cannot_approve_their_own_plan_but_an_administrator_can(): void
    {
        $plan = ImprovementPlan::where('teacher_id', $this->other->id)->first();
        $plan->update(['teacher_id' => $this->chief->id, 'status' => 'awaiting_chief']);

        $this->forbidden(fn () => $this->svc->approve($plan->fresh(), $this->chief));
        $this->svc->approve($plan->fresh(), $this->admin);

        $this->assertSame('approved', $plan->fresh()->status);
    }

    public function test_complete_needs_every_action_closed(): void
    {
        $this->toStage('approved');
        $action = $this->plan->actions()->first();

        try {
            $this->svc->complete($this->plan->fresh(), $this->auh);
            $this->fail('open actions block completion');
        } catch (\DomainException $e) {
            $this->assertNotInstanceOf(PlanForbiddenException::class, $e);
        }

        $action->update(['status' => 'done']);
        $this->forbidden(fn () => $this->svc->complete($this->plan->fresh(), $this->teacher));
        $this->svc->complete($this->plan->fresh(), $this->auh);
        $this->assertSame('completed', $this->plan->fresh()->status);
        $this->assertNotNull($this->plan->fresh()->completed_at);
    }

    public function test_suggested_focus_is_the_two_lowest_scoring_sections(): void
    {
        [$teacher, $ids] = $this->classFor('Elena Cruz', 'Subject Y', 1);
        $period = $this->openedPeriod();
        $sections = Section::where('form_id', $this->form()->id)->orderBy('number')->with('items')->get();
        $answers = [];
        foreach ($sections as $s) {
            $score = match ($s->number) { 3 => 2, 5 => 3, default => 5 };
            foreach ($s->items as $item) {
                $answers[$item->id] = $score;
            }
        }
        app(StudentEvaluationService::class)->submit(Task::where('student_id', $ids[0])->firstOrFail(), $answers, null, null);
        $this->finalizePeriod($period);
        $plan = ImprovementPlan::create(['period_id' => $period->id, 'teacher_id' => $teacher->id, 'status' => 'draft']);

        $focus = $this->svc->suggestedFocus($plan);

        $this->assertCount(2, $focus);
        $this->assertSame('PRESENTATION OF LESSONS', $focus[0]['title']);
        $this->assertSame(2.0, $focus[0]['mean']);
        $this->assertSame('STUDENT INVOLVEMENT', $focus[1]['title']);
    }

    public function test_suggested_focus_is_empty_without_results(): void
    {
        $plan = ImprovementPlan::create(['period_id' => $this->period->id, 'teacher_id' => $this->chief->id, 'status' => 'draft']);

        $this->assertSame([], $this->svc->suggestedFocus($plan));
    }
}

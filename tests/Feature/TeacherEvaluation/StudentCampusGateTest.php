<?php

namespace Tests\Feature\TeacherEvaluation;

use App\Models\HR\OnlinePunchNetworkRule;
use App\Models\TeacherEvaluation\Acknowledgement;
use App\Models\TeacherEvaluation\Item;
use App\Models\TeacherEvaluation\Period;
use App\Models\TeacherEvaluation\Response;
use App\Models\TeacherEvaluation\Task;
use App\Services\TeacherEvaluation\PeriodService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\Support\CreatesReportViewers;
use Tests\Support\CreatesTeacherEvaluationFixtures;
use Tests\TestCase;

class StudentCampusGateTest extends TestCase
{
    use RefreshDatabase, CreatesTeacherEvaluationFixtures, CreatesReportViewers;

    private const CAMPUS = '203.0.113.9';
    private const HOME = '198.51.100.7';

    private int $studentId;
    private Period $period;
    private Task $task;

    protected function setUp(): void
    {
        parent::setUp();

        $section = $this->section();
        [$this->studentId] = $this->enroll($section, 1);
        $this->teach($this->teacher(), $this->subject(), $section);
        $svc = app(PeriodService::class);
        $this->period = $svc->create(['academic_term_id' => $this->term()->id, 'form_id' => $this->form()->id, 'name' => 'Sem 2']);
        $svc->open($this->period, $this->employee());
        $this->task = Task::where('student_id', $this->studentId)->firstOrFail();
        $this->loginAsStudent($this->studentId);
    }

    private function campusRule(): void
    {
        OnlinePunchNetworkRule::create(['label' => 'Test campus', 'cidr' => '203.0.113.0/24', 'is_active' => true]);
    }

    private function acknowledge(): void
    {
        app(\App\Services\TeacherEvaluation\StudentEvaluationService::class)->acknowledge($this->studentId, $this->period);
    }

    private function fromIp(string $ip): static
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip]);
    }

    private function fullAnswers(): array
    {
        return Item::pluck('id')->mapWithKeys(fn ($id) => [$id => 5])->all();
    }

    // ── campus network gate ────────────────────────────────────────────────────

    public function test_gate_is_open_when_no_campus_network_is_configured(): void
    {
        $this->acknowledge();

        $this->fromIp(self::HOME)->get(route('student-portal.teacher-evaluations.show', $this->task))->assertOk();
    }

    public function test_student_off_campus_cannot_open_draft_or_submit(): void
    {
        $this->campusRule();
        $this->acknowledge();
        $message = \App\Http\Middleware\EnsureStudentOnCampus::MESSAGE;

        $this->fromIp(self::HOME)->get(route('student-portal.teacher-evaluations.show', $this->task))
            ->assertRedirect(route('student-portal.teacher-evaluations.index'))->assertSessionHas('error', $message);
        $this->fromIp(self::HOME)->putJson(route('student-portal.teacher-evaluations.draft', $this->task), ['answers' => []])
            ->assertForbidden()->assertJson(['message' => $message]);
        $this->fromIp(self::HOME)->postJson(route('student-portal.teacher-evaluations.submit', $this->task), ['answers' => $this->fullAnswers()])
            ->assertForbidden();

        $this->assertSame(0, Response::count());
        $this->assertSame('pending', $this->task->fresh()->status);
    }

    public function test_student_on_campus_can_evaluate(): void
    {
        $this->campusRule();
        $this->acknowledge();

        $this->fromIp(self::CAMPUS)->get(route('student-portal.teacher-evaluations.show', $this->task))->assertOk();
        $this->fromIp(self::CAMPUS)->postJson(route('student-portal.teacher-evaluations.submit', $this->task), ['answers' => $this->fullAnswers()])->assertOk();
        $this->assertSame(1, Response::count());
    }

    public function test_a_forged_forwarded_for_header_does_not_pass_the_gate(): void
    {
        $this->campusRule();
        $this->acknowledge();

        $this->fromIp(self::HOME)->withHeaders(['X-Forwarded-For' => self::CAMPUS, 'CF-Connecting-IP' => self::CAMPUS])
            ->putJson(route('student-portal.teacher-evaluations.draft', $this->task), ['answers' => []])
            ->assertForbidden();
    }

    public function test_turning_the_requirement_off_lets_an_off_campus_student_through(): void
    {
        $this->campusRule();
        $this->acknowledge();
        $this->period->update(['campus_only' => false]);

        $this->fromIp(self::HOME)->get(route('student-portal.teacher-evaluations.show', $this->task))->assertOk();
    }

    public function test_index_stays_reachable_off_campus_and_says_it_is_blocked(): void
    {
        $this->campusRule();

        $this->fromIp(self::HOME)->get(route('student-portal.teacher-evaluations.index'))
            ->assertOk()->assertInertia(fn ($page) => $page->where('campus_blocked', true)->has('tasks', 1));
        $this->fromIp(self::CAMPUS)->get(route('student-portal.teacher-evaluations.index'))
            ->assertInertia(fn ($page) => $page->where('campus_blocked', false));
    }

    public function test_other_student_portal_pages_are_not_gated(): void
    {
        $this->campusRule();

        $this->fromIp(self::HOME)->get(route('student-portal.dashboard'))
            ->assertOk()->assertInertia(fn ($page) => $page->where('teacher_evaluation.campus_blocked', true));
    }

    // ── briefing ───────────────────────────────────────────────────────────────

    public function test_the_form_sends_an_unacknowledged_student_to_the_briefing(): void
    {
        $this->get(route('student-portal.teacher-evaluations.show', $this->task))
            ->assertRedirect(route('student-portal.teacher-evaluations.briefing', ['task' => $this->task->id]));
        $this->putJson(route('student-portal.teacher-evaluations.draft', $this->task), ['answers' => []])->assertForbidden();
        $this->postJson(route('student-portal.teacher-evaluations.submit', $this->task), ['answers' => $this->fullAnswers()])->assertForbidden();
        $this->assertSame(0, Response::count());
    }

    public function test_briefing_shows_the_scale_and_the_period(): void
    {
        $this->get(route('student-portal.teacher-evaluations.briefing', ['task' => $this->task->id]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('StudentPortal/TeacherEvaluation/Briefing')
                ->where('period.name', 'Sem 2')->has('scale', 5)->where('task', $this->task->id));
    }

    public function test_accepting_is_required_and_is_recorded_once_per_period(): void
    {
        $this->post(route('student-portal.teacher-evaluations.accept'), ['task' => $this->task->id])->assertSessionHasErrors('agree');
        $this->assertSame(0, Acknowledgement::count());

        $this->post(route('student-portal.teacher-evaluations.accept'), ['agree' => true, 'task' => $this->task->id])
            ->assertRedirect(route('student-portal.teacher-evaluations.show', $this->task->id));
        $this->post(route('student-portal.teacher-evaluations.accept'), ['agree' => true])
            ->assertRedirect(route('student-portal.teacher-evaluations.index'));

        $this->assertSame(1, Acknowledgement::where('period_id', $this->period->id)->where('student_id', $this->studentId)->count());
        $this->get(route('student-portal.teacher-evaluations.show', $this->task))->assertOk();
    }

    public function test_an_acknowledged_student_skips_the_briefing(): void
    {
        $this->acknowledge();

        $this->get(route('student-portal.teacher-evaluations.briefing', ['task' => $this->task->id]))
            ->assertRedirect(route('student-portal.teacher-evaluations.show', $this->task->id));
    }

    public function test_the_briefing_is_campus_gated_too(): void
    {
        $this->campusRule();

        $this->fromIp(self::HOME)->post(route('student-portal.teacher-evaluations.accept'), ['agree' => true])
            ->assertRedirect(route('student-portal.teacher-evaluations.index'));
        $this->assertSame(0, Acknowledgement::count());
    }

    public function test_the_acknowledgement_keeps_nothing_about_the_answers(): void
    {
        $this->assertEqualsCanonicalizing(
            ['id', 'period_id', 'student_id', 'accepted_at', 'created_at', 'updated_at'],
            Schema::getColumnListing('teacher_eval_acknowledgements'),
        );
        $this->assertNotContains('student_id', Schema::getColumnListing('teacher_eval_responses'));
    }

    // ── CID kill switch ────────────────────────────────────────────────────────

    public function test_cid_can_turn_the_campus_requirement_off_and_on(): void
    {
        $chief = $this->userWithRole('CID Chief', ['cid.teacher-eval.manage']);

        $this->actingAs($chief)->put(route('cid.teacher-evaluations.campus-only', $this->period), ['campus_only' => false])->assertSessionHas('success');
        $this->assertFalse($this->period->fresh()->campus_only);

        $this->actingAs($chief)->put(route('cid.teacher-evaluations.campus-only', $this->period), ['campus_only' => true]);
        $this->assertTrue($this->period->fresh()->campus_only);
    }

    public function test_only_cid_managers_can_change_the_campus_requirement(): void
    {
        $nobody = $this->viewerWith([]);

        $this->actingAs($nobody)->put(route('cid.teacher-evaluations.campus-only', $this->period), ['campus_only' => false])->assertForbidden();
        $this->assertTrue($this->period->fresh()->campus_only);
    }
}

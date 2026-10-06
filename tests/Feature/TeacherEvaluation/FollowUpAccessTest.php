<?php

namespace Tests\Feature\TeacherEvaluation;

use App\Models\TeacherEvaluation\Conference;
use App\Models\TeacherEvaluation\ImprovementPlan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Support\CreatesReportViewers;
use Tests\Support\CreatesTeacherEvaluationFixtures;
use Tests\TestCase;

class FollowUpAccessTest extends TestCase
{
    use RefreshDatabase, CreatesTeacherEvaluationFixtures, CreatesReportViewers;

    private $period;
    private $ganzon;
    private $abando;
    private $auh;
    private $otherAuh;
    private $chief;
    private ImprovementPlan $plan;
    private Conference $conference;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        [$this->period, [$this->ganzon, $this->abando], $this->auh] = $this->releasedTeachers(['Mary Ann Ganzon', 'Darrell Abando']);
        foreach ([$this->ganzon, $this->abando] as $t) {
            $this->userRoleFor($t, 'Faculty', ['cid.teacher-eval.view-own']);
        }
        $this->otherAuh = $this->userWithRole('AUH', ['cid.teacher-eval.plan', 'cid.teacher-eval.view-unit']);
        $this->chief = $this->userWithRole('CID Chief', ['cid.teacher-eval.manage', 'cid.teacher-eval.view-unit']);
        $this->plan = ImprovementPlan::where('teacher_id', $this->ganzon->id)->first();
        $this->conference = Conference::where('teacher_id', $this->ganzon->id)->first();
    }

    /** Give an existing user a role + permissions (the fixture releasedTeachers creates plain teachers). */
    private function userRoleFor($user, string $role, array $permissions): void
    {
        $roleModel = \App\Models\Role::firstOrCreate(['name' => $role]);
        foreach ($permissions as $name) {
            $roleModel->permissions()->syncWithoutDetaching([\App\Models\Permission::firstOrCreate(['name' => $name], ['module' => 'CID', 'description' => $name])->id]);
        }
        $user->roles()->syncWithoutDetaching([$roleModel->id]);
    }

    private function mine(string $name, array $extra = []): string
    {
        return route("my-evaluations.$name", array_merge([$this->period], $extra));
    }

    private function unit(string $name, array $extra = [], $teacher = null): string
    {
        return route("unit-evaluations.$name", array_merge([$this->period, $teacher ?? $this->ganzon], $extra));
    }

    private function hold(string $notes = 'Confidential discussion'): void
    {
        $this->conference->update(['status' => 'held', 'held_at' => now(), 'notes' => $notes]);
    }

    public function test_a_teacher_sees_their_own_conference_notes_and_plan_on_the_evaluation_page(): void
    {
        $this->hold();
        $this->plan->actions()->create(['focus' => 'Mastery', 'action' => 'Read two papers']);

        $this->actingAs($this->ganzon)->get($this->mine('show'))
            ->assertOk()
            ->assertInertia(fn ($p) => $p->where('followup.conference.status', 'held')
                ->where('followup.conference.notes', 'Confidential discussion')
                ->where('followup.plan.status', 'draft')
                ->has('followup.plan.actions', 1));
    }

    public function test_another_teacher_never_sees_those_notes(): void
    {
        $this->hold('Ganzon only');
        Conference::where('teacher_id', $this->abando->id)->update(['status' => 'held', 'notes' => 'Abando only']);

        $this->actingAs($this->abando)->get($this->mine('show'))
            ->assertInertia(fn ($p) => $p->where('followup.conference.notes', 'Abando only'));
    }

    public function test_teacher_acknowledges_agrees_returns_and_records_progress_through_the_endpoints(): void
    {
        $this->actingAs($this->ganzon);

        $this->postJson($this->mine('conference.acknowledge'), ['comment' => 'Thanks'])->assertStatus(422); // not held yet
        $this->hold();
        $this->postJson($this->mine('conference.acknowledge'), ['comment' => 'Thanks'])->assertOk();
        $this->assertNotNull($this->conference->fresh()->teacher_ack_at);

        $this->postJson($this->mine('plan.agree'))->assertStatus(422); // draft
        $this->plan->update(['status' => 'awaiting_teacher']);
        $this->postJson($this->mine('plan.return'), [])->assertStatus(422); // note required
        $this->postJson($this->mine('plan.return'), ['note' => 'Dates are too tight'])->assertOk();
        $this->assertSame('draft', $this->plan->fresh()->status);

        $this->plan->refresh()->update(['status' => 'awaiting_teacher']); // refresh: the endpoint changed the row behind this instance
        $this->postJson($this->mine('plan.agree'))->assertOk();
        $this->assertSame('awaiting_auh', $this->plan->fresh()->status);

        $action = $this->plan->actions()->create(['focus' => 'Mastery', 'action' => 'Read two papers']);
        $this->plan->update(['status' => 'approved']);
        $this->putJson($this->mine('plan.progress', [$action]), ['status' => 'in_progress', 'note' => 'Started'])->assertOk();
        $this->assertSame('in_progress', $action->fresh()->status);
    }

    public function test_teacher_endpoints_only_ever_touch_the_signed_in_teachers_rows(): void
    {
        $this->hold();
        $this->plan->update(['status' => 'awaiting_teacher']);

        // Abando posts to the same period URLs: only Abando's own (draft) plan is in scope.
        $this->actingAs($this->abando)->postJson($this->mine('plan.agree'))->assertStatus(422);
        $this->actingAs($this->abando)->postJson($this->mine('conference.acknowledge'))->assertStatus(422);
        $this->assertSame('awaiting_teacher', $this->plan->fresh()->status);
        $this->assertNull($this->conference->fresh()->teacher_ack_at);

        $foreignAction = $this->plan->actions()->create(['focus' => 'x', 'action' => 'y']);
        $this->plan->update(['status' => 'approved']);
        ImprovementPlan::where('teacher_id', $this->abando->id)->update(['status' => 'approved']); // so the lookup, not the stage, is what fails
        $this->actingAs($this->abando)->putJson($this->mine('plan.progress', [$foreignAction]), ['status' => 'done'])->assertNotFound();
    }

    public function test_teacher_endpoints_need_the_view_own_permission(): void
    {
        $this->actingAs($this->userWithRole('Staff'))->postJson($this->mine('plan.agree'))->assertForbidden();
    }

    public function test_the_auh_reads_notes_and_authors_a_plan_end_to_end(): void
    {
        $this->hold();
        $this->actingAs($this->auh);

        $this->getJson($this->unit('followup'))->assertOk()
            ->assertJsonPath('conference.notes', 'Confidential discussion')
            ->assertJsonStructure(['plan' => ['actions'], 'suggestions']);

        $this->postJson($this->unit('plan.send'))->assertStatus(422); // no actions yet
        $created = $this->postJson($this->unit('plan.actions.store'), ['focus' => 'Presentation', 'action' => 'Use icebreakers', 'timeline' => '2 weeks', 'due_date' => '2026-11-15'])->assertOk();
        $actionId = $created->json('action.id');
        $this->putJson($this->unit('plan.actions.update', [$actionId]), ['focus' => 'Presentation', 'action' => 'Use two icebreakers per week'])->assertOk();
        $this->postJson($this->unit('plan.actions.store'), ['focus' => '', 'action' => 'x'])->assertStatus(422);
        $this->deleteJson($this->unit('plan.actions.destroy', [$actionId]))->assertOk();
        $this->postJson($this->unit('plan.actions.store'), ['focus' => 'Presentation', 'action' => 'Use icebreakers'])->assertOk();

        $this->postJson($this->unit('plan.send'))->assertOk();
        $this->assertSame('awaiting_teacher', $this->plan->fresh()->status);

        $this->plan->update(['status' => 'awaiting_auh']);
        $this->postJson($this->unit('plan.confirm'))->assertOk();
        $this->assertSame('awaiting_chief', $this->plan->fresh()->status);

        $this->postJson($this->unit('plan.return'), ['note' => 'Reword the first action'])->assertForbidden(); // awaiting_chief: only the chief may return
        $this->plan->update(['status' => 'approved']);
        $this->plan->actions()->update(['status' => 'done']);
        $this->postJson($this->unit('plan.complete'))->assertOk();
        $this->assertSame('completed', $this->plan->fresh()->status);
    }

    public function test_another_auh_and_a_plain_teacher_are_locked_out_of_a_unit_teachers_follow_up(): void
    {
        $this->hold();

        $this->actingAs($this->otherAuh)->getJson($this->unit('followup'))->assertForbidden(); // not their unit: no plan, no notes
        $this->actingAs($this->otherAuh)->postJson($this->unit('plan.actions.store'), ['focus' => 'x', 'action' => 'y'])->assertForbidden();
        $this->actingAs($this->otherAuh)->postJson($this->unit('plan.send'))->assertForbidden();
        $this->actingAs($this->ganzon)->getJson($this->unit('followup'))->assertForbidden(); // no plan permission
        $this->actingAs($this->abando)->postJson($this->unit('plan.send'))->assertForbidden();
        $this->assertSame('draft', $this->plan->fresh()->status);
    }

    public function test_the_chief_acts_as_auh_only_when_the_teacher_has_none(): void
    {
        $chiefAuh = $this->userWithRole('CID Chief', ['cid.teacher-eval.plan']);
        $this->plan->update(['auh_id' => null]);

        $this->actingAs($chiefAuh)->postJson($this->unit('plan.actions.store'), ['focus' => 'x', 'action' => 'y'])->assertOk();

        $this->plan->update(['auh_id' => $this->auh->id]);
        $this->actingAs($chiefAuh)->postJson($this->unit('plan.actions.store'), ['focus' => 'x', 'action' => 'y'])->assertForbidden();
    }

    public function test_unit_page_lists_follow_up_stages_and_rows_carry_teacher_ids(): void
    {
        $this->plan->update(['status' => 'awaiting_teacher']);

        $this->actingAs($this->auh)->get(route('unit-evaluations.show', $this->period))
            ->assertOk()
            ->assertInertia(fn ($p) => $p->where("followups.{$this->ganzon->id}.plan_status", 'awaiting_teacher')
                ->where("followups.{$this->ganzon->id}.conference_status", 'to_schedule')
                ->where('data.units.0.rows.1.teacher_id', $this->ganzon->id)); // rows are sorted by name: Abando, then Ganzon
    }
}

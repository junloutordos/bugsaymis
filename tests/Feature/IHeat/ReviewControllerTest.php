<?php

namespace Tests\Feature\IHeat;

use App\Models\Committee;
use App\Models\HR\HazardSetting;
use App\Models\IHeat\Assessment;
use App\Models\IHeat\Cycle;
use App\Models\User;
use App\Services\IHeat\IHeatWorkflowService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ReviewControllerTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Support\AssumesSignerPin;

    private User $employee;
    private User $chair;
    private User $m1;
    private Cycle $cycle;

    protected function setUp(): void
    {
        parent::setUp();
        $this->employee = $this->plantilla('Emp Loyee');
        $this->chair    = $this->plantilla('Chair Person');
        $this->m1       = $this->plantilla('Member One');

        $committee = Committee::create(['name' => 'Hazard Allowance Committee', 'head_id' => $this->chair->id]);
        $committee->members()->attach($this->m1->id, ['role' => 'member']);
        HazardSetting::create(['committee_id' => $committee->id]);

        $this->cycle = $this->flow()->openCycle($this->chair, '2026 Assessment', '2026-12-01', '2026-12-31');
    }

    private function plantilla(string $name): User
    {
        return User::factory()->create(['name' => $name, 'status' => 'active', 'emp_category' => 'Plantilla Non-Teaching', 'badge_id' => (string) random_int(1000, 999999)]);
    }

    private function flow(): IHeatWorkflowService
    {
        return app(IHeatWorkflowService::class);
    }

    private function submitted(?User $who = null): Assessment
    {
        $who ??= $this->employee;
        $a = $this->flow()->startOrGet($who, $this->cycle);
        $this->flow()->saveDraft($a, $who, [
            'a' => 4, 'b' => ['biological' => 2, 'chemical' => 5, 'physical' => 2, 'radiological' => 1, 'mechanical_electrical' => 1, 'environmental' => 1, 'disaster_emergency' => 1],
            'c' => 5, 'd' => 1, 'e' => [],
        ], 'Chemistry Laboratory');

        return $this->flow()->submit($a->fresh(), $who, true, null);
    }

    public function test_the_queue_is_for_reviewers_only_and_lists_submitted_work_without_the_reviewers_own(): void
    {
        $this->flow()->startOrGet($this->plantilla('Just Draft'), $this->cycle); // drafts never appear
        $this->submitted();
        $mine = $this->submitted($this->m1);

        $this->actingAs($this->employee)->get('/iheat/review')->assertForbidden();

        $this->actingAs($this->m1)->get('/iheat/review')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('IHeat/Review')
            ->has('rows', 1)
            ->where('rows.0.employee', 'Emp Loyee')
            ->where('rows.0.status', 'submitted')
            ->where('counts.all', 1));

        $this->assertNotNull($mine); // own submission exists but is not in m1's queue
        $this->actingAs($this->chair)->get('/iheat/review?status=returned')->assertInertia(fn (Assert $page) => $page->has('rows', 0));
    }

    public function test_a_reviewer_cannot_open_their_own_assessment_or_a_draft(): void
    {
        $own = $this->submitted($this->m1);
        $draft = $this->flow()->startOrGet($this->plantilla('Dra Ft'), $this->cycle);

        $this->actingAs($this->m1)->get("/iheat/review/{$own->id}")->assertForbidden();
        $this->actingAs($this->chair)->get("/iheat/review/{$draft->id}")->assertNotFound();
    }

    public function test_show_then_begin_review_then_decide_with_the_revision_the_page_showed(): void
    {
        $a = $this->submitted();

        $this->actingAs($this->chair)->get("/iheat/review/{$a->id}")->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('IHeat/ReviewShow')
            ->where('assessment.status', 'submitted')
            ->where('assessment.employee.name', 'Emp Loyee')
            ->where('assessment.declared_index', '3.15')
            ->where('assessment.can_begin', true)
            ->where('assessment.my_signoff', null));

        $this->actingAs($this->chair)->post("/iheat/review/{$a->id}/begin")->assertRedirect();
        $a = $a->fresh();
        $this->assertSame(Assessment::UNDER_REVIEW, $a->status);

        // The decision must name a revision.
        $this->actingAs($this->chair)->postJson("/iheat/review/{$a->id}/decide", ['decision' => 'approved'])->assertStatus(422);

        $this->actingAs($this->chair)->post("/iheat/review/{$a->id}/decide", ['revision' => $a->revision, 'decision' => 'approved'])->assertRedirect();
        $this->actingAs($this->m1)->post("/iheat/review/{$a->id}/decide", ['revision' => $a->revision, 'decision' => 'approved'])->assertRedirect();

        $a = $a->fresh();
        $this->assertSame(Assessment::APPROVED, $a->status);
        $this->assertCount(2, $a->signatories);
    }

    public function test_adjust_bumps_the_revision_and_makes_an_old_decision_fail(): void
    {
        $a = $this->submitted();
        $this->actingAs($this->chair)->post("/iheat/review/{$a->id}/begin");
        $seen = $a->fresh()->revision;

        $this->actingAs($this->chair)->post("/iheat/review/{$a->id}/adjust", ['revision' => $seen, 'component' => 'd', 'value' => 4, 'reason' => 'Controls are limited.'])->assertRedirect();
        $this->assertSame('3.60', $a->fresh()->final_index);

        $this->actingAs($this->m1)->post("/iheat/review/{$a->id}/decide", ['revision' => $seen, 'decision' => 'approved'])
            ->assertSessionHasErrors('_error');
        $this->assertSame(Assessment::UNDER_REVIEW, $a->fresh()->status);
    }

    public function test_return_with_component_comments_reaches_the_employee(): void
    {
        $a = $this->submitted();
        $this->actingAs($this->chair)->post("/iheat/review/{$a->id}/begin");

        $this->actingAs($this->chair)->post("/iheat/review/{$a->id}/decide", [
            'revision' => $a->fresh()->revision, 'decision' => 'returned', 'remarks' => 'Please re-check B.', 'comments' => ['b' => 'Prep room only.'],
        ])->assertRedirect();

        $this->actingAs($this->employee)->get('/iheat')->assertInertia(fn (Assert $page) => $page
            ->where('assessment.status', 'returned')
            ->where('assessment.events.3.comments.b', 'Prep room only.'));
    }

    public function test_a_user_without_a_seat_cannot_decide(): void
    {
        $a = $this->submitted();
        $this->actingAs($this->chair)->post("/iheat/review/{$a->id}/begin");
        $outsider = $this->plantilla('Out Sider');

        $this->actingAs($outsider)->post("/iheat/review/{$a->id}/decide", ['revision' => 1, 'decision' => 'approved'])->assertForbidden();
    }

    public function test_review_actions_are_blocked_while_viewing_as_someone_else(): void
    {
        $blocked = config('impersonation.blocked_routes');
        foreach (['iheat.review.begin', 'iheat.review.adjust', 'iheat.review.decide'] as $name) {
            $this->assertContains($name, $blocked, $name);
        }
    }
}

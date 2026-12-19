<?php

namespace Tests\Feature\IHeat;

use App\Models\Committee;
use App\Models\HR\HazardSetting;
use App\Models\IHeat\Assessment;
use App\Models\IHeat\Cycle;
use App\Models\User;
use App\Services\IHeat\IHeatWorkflowService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class MyAssessmentControllerTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Support\AssumesSignerPin;

    private const PNG = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    private User $employee;
    private User $other;
    private User $chair;
    private Cycle $cycle;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('s3');

        $this->employee = $this->plantilla('Emp Loyee');
        $this->other    = $this->plantilla('Oth Er');
        $this->chair    = $this->plantilla('Chair Person');

        $committee = Committee::create(['name' => 'Hazard Allowance Committee', 'head_id' => $this->chair->id]);
        HazardSetting::create(['committee_id' => $committee->id]);

        $this->cycle = app(IHeatWorkflowService::class)->openCycle($this->chair, '2026 Assessment', '2026-12-01', '2026-12-31');
    }

    private function plantilla(string $name): User
    {
        return User::factory()->create([
            'name' => $name, 'status' => 'active', 'emp_category' => 'Plantilla Non-Teaching', 'badge_id' => (string) random_int(1000, 999999),
            'position' => 'Chemist II',
        ]);
    }

    private function answers(): array
    {
        return [
            'a' => 4,
            'b' => ['biological' => 2, 'chemical' => 5, 'physical' => 2, 'radiological' => 1, 'mechanical_electrical' => 1, 'environmental' => 1, 'disaster_emergency' => 1],
            'c' => 5, 'd' => 1, 'e' => [],
        ];
    }

    public function test_employee_sees_the_page_with_prefill_and_rubric(): void
    {
        $this->actingAs($this->employee)->get('/iheat')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('IHeat/MyAssessment')
                ->where('cycle.name', '2026 Assessment')
                ->where('assessment', null)
                ->where('prefill.name', 'Emp Loyee')
                ->where('prefill.position', 'Chemist II')
                ->has('rubric.b', 7)
                ->where('abilities.self', true)
                ->where('abilities.review', false));
    }

    public function test_user_outside_the_roster_is_refused(): void
    {
        $student = User::factory()->create(['status' => 'active', 'emp_category' => null, 'badge_id' => null]);

        $this->actingAs($student)->get('/iheat')->assertForbidden();
        $this->actingAs($student)->postJson('/iheat/start')->assertForbidden();
        $this->actingAs($student)->putJson('/iheat/draft', ['answers' => ['a' => 1]])->assertForbidden();
    }

    public function test_start_creates_a_draft_and_the_page_returns_it(): void
    {
        $this->actingAs($this->employee)->post('/iheat/start')->assertRedirect();

        $a = Assessment::where('user_id', $this->employee->id)->firstOrFail();
        $this->assertSame(Assessment::DRAFT, $a->status);

        $this->actingAs($this->employee)->get('/iheat')->assertInertia(fn (Assert $page) => $page
            ->where('assessment.status', 'draft')
            ->where('assessment.editable', true)
            ->has('assessment.events', 1));
    }

    public function test_draft_autosave_only_touches_the_callers_own_assessment(): void
    {
        $this->actingAs($this->employee)->post('/iheat/start');
        $this->actingAs($this->other)->post('/iheat/start');

        $this->actingAs($this->employee)->putJson('/iheat/draft', ['answers' => $this->answers(), 'workstation' => 'Chemistry Laboratory'])
            ->assertOk()->assertJson(['ok' => true]);

        $mine = Assessment::where('user_id', $this->employee->id)->first();
        $theirs = Assessment::where('user_id', $this->other->id)->first();
        $this->assertSame(4, $mine->answers['a']);
        $this->assertSame('Chemistry Laboratory', $mine->workstation);
        $this->assertNull($theirs->answers);
    }

    public function test_draft_on_a_closed_cycle_is_refused_with_a_plain_message(): void
    {
        $this->actingAs($this->employee)->post('/iheat/start');
        app(IHeatWorkflowService::class)->closeCycle($this->cycle, $this->chair);

        $this->actingAs($this->employee)->putJson('/iheat/draft', ['answers' => ['a' => 1]])
            ->assertStatus(422)->assertJson(['message' => 'This assessment cycle is closed.']);
    }

    public function test_submit_scores_and_a_missing_consent_is_refused(): void
    {
        $this->actingAs($this->employee)->post('/iheat/start');
        $this->actingAs($this->employee)->putJson('/iheat/draft', ['answers' => $this->answers(), 'workstation' => 'Lab']);

        $this->actingAs($this->employee)->post('/iheat/submit', ['consent' => false])
            ->assertSessionHasErrors('_error');
        $this->assertSame(Assessment::DRAFT, Assessment::first()->status);

        $this->actingAs($this->employee)->post('/iheat/submit', ['consent' => true, 'feedback' => 'Clear form.'])
            ->assertRedirect();

        $a = Assessment::first();
        $this->assertSame(Assessment::SUBMITTED, $a->status);
        $this->assertSame('3.15', $a->declared_index);

        $this->actingAs($this->employee)->get('/iheat')->assertInertia(fn (Assert $page) => $page
            ->where('assessment.status', 'submitted')
            ->where('assessment.editable', false)
            ->where('assessment.tracker.current', 1)
            ->where('assessment.declared_index', '3.15'));
    }

    public function test_events_hide_committee_member_names_from_the_employee(): void
    {
        $this->actingAs($this->employee)->post('/iheat/start');
        $a = Assessment::first();
        $a->events()->create(['actor_id' => $this->chair->id, 'type' => 'returned', 'body' => 'Please re-check.', 'meta' => ['comments' => ['b' => 'Prep room only.']]]);

        $json = $this->actingAs($this->employee)->get('/iheat')->viewData('page')['props']['assessment']['events'];
        $last = collect($json)->last();

        $this->assertSame('Please re-check.', $last['body']);
        $this->assertSame('Prep room only.', $last['comments']['b']);
        $this->assertStringNotContainsString('Chair Person', json_encode($json));
    }

    public function test_evidence_upload_validates_the_real_type_and_is_private(): void
    {
        $this->actingAs($this->employee)->post('/iheat/start');
        $a = Assessment::first();

        $this->actingAs($this->employee)->postJson('/iheat/evidence', ['evidence_base64' => 'data:image/png;base64,'.base64_encode('not an image')])
            ->assertStatus(422);

        $this->actingAs($this->employee)->postJson('/iheat/evidence', ['evidence_base64' => self::PNG])->assertOk();
        $key = $a->fresh()->evidence_key;
        $this->assertNotNull($key);
        Storage::disk('s3')->assertExists($key);

        $this->actingAs($this->employee)->get("/iheat/evidence/{$a->id}")->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->actingAs($this->other)->get("/iheat/evidence/{$a->id}")->assertNotFound();
        $this->actingAs($this->chair)->get("/iheat/evidence/{$a->id}")->assertOk(); // committee seat
    }

    public function test_mutating_routes_are_blocked_while_viewing_as_someone_else(): void
    {
        $blocked = config('impersonation.blocked_routes');
        foreach (['iheat.my.start', 'iheat.my.draft', 'iheat.my.submit', 'iheat.my.evidence.store', 'iheat.my.restart'] as $name) {
            $this->assertContains($name, $blocked, $name);
        }
    }

    public function test_restart_route_reopens_a_declined_assessment(): void
    {
        $this->actingAs($this->employee)->post('/iheat/restart')->assertRedirect()->assertSessionHasErrors('_error'); // nothing to restart

        $this->actingAs($this->employee)->post('/iheat/start');
        $a = Assessment::first();
        $a->update(['status' => Assessment::DECLINED, 'decided_at' => now()]);

        $this->actingAs($this->employee)->post('/iheat/restart')->assertRedirect()->assertSessionDoesntHaveErrors();
        $this->assertSame(Assessment::DRAFT, $a->fresh()->status);
    }
}

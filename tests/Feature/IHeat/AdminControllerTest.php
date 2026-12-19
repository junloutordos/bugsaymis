<?php

namespace Tests\Feature\IHeat;

use App\Models\Committee;
use App\Models\HR\HazardSetting;
use App\Models\IHeat\Assessment;
use App\Models\IHeat\Cycle;
use App\Models\IHeat\Rubric;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\IHeat\IHeatWorkflowService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AdminControllerTest extends TestCase
{
    use RefreshDatabase;

    private User $hr;
    private User $member;

    protected function setUp(): void
    {
        parent::setUp();
        $this->hr = User::factory()->create(['status' => 'active']);
        $role = Role::create(['name' => 'HRX']);
        $role->permissions()->attach(Permission::where('name', 'iheat.manage')->firstOrFail()->id);
        $this->hr->roles()->attach($role->id);

        $this->member = User::factory()->create(['status' => 'active', 'emp_category' => 'Plantilla Non-Teaching', 'badge_id' => '4455']);
        $committee = Committee::create(['name' => 'Hazard Allowance Committee', 'head_id' => $this->member->id]);
        HazardSetting::create(['committee_id' => $committee->id]);
    }

    private function weights(array $override = []): array
    {
        return array_merge(['a' => 20, 'b' => 20, 'c' => 10, 'd' => 20, 'e' => 30], $override);
    }

    public function test_only_managers_can_use_the_admin_tab(): void
    {
        $this->actingAs($this->member)->get('/iheat/admin')->assertForbidden();
        $this->actingAs($this->member)->post('/iheat/admin/cycles', ['name' => 'x', 'opens_on' => '2026-12-01', 'closes_on' => '2026-12-31'])->assertForbidden();

        $this->actingAs($this->hr)->get('/iheat/admin')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('IHeat/Admin')->where('rubric.version', 1)->has('cycles', 0)->where('abilities.manage', true));
    }

    public function test_open_and_close_a_cycle_and_refuse_a_second_open_one(): void
    {
        $this->actingAs($this->hr)->post('/iheat/admin/cycles', ['name' => '2026 Assessment', 'opens_on' => '2026-12-01', 'closes_on' => '2026-12-31'])->assertRedirect();
        $cycle = Cycle::firstOrFail();
        $this->assertTrue($cycle->isOpen());

        $this->actingAs($this->hr)->post('/iheat/admin/cycles', ['name' => 'Again', 'opens_on' => '2027-01-01', 'closes_on' => '2027-01-31'])
            ->assertSessionHasErrors('_error');

        $this->actingAs($this->hr)->post("/iheat/admin/cycles/{$cycle->id}/close")->assertRedirect();
        $this->assertSame(Cycle::CLOSED, $cycle->fresh()->status);
    }

    public function test_the_index_counts_assessments_per_cycle(): void
    {
        $cycle = app(IHeatWorkflowService::class)->openCycle($this->hr, '2026 Assessment', '2026-12-01', '2026-12-31');
        Assessment::create(['cycle_id' => $cycle->id, 'user_id' => $this->member->id, 'status' => Assessment::DRAFT]);

        $this->actingAs($this->hr)->get('/iheat/admin')->assertInertia(fn (Assert $page) => $page
            ->where('cycles.0.name', '2026 Assessment')->where('cycles.0.counts.draft', 1)->where('cycles.0.open', true));
    }

    public function test_saving_the_rubric_creates_a_new_version_and_leaves_the_old_one_alone(): void
    {
        $v1 = Rubric::latestVersion();

        $this->actingAs($this->hr)->put('/iheat/admin/rubric', [
            'weights' => $this->weights(),
            'texts'   => ['a' => [['score' => 1, 'label' => 'Desk work', 'description' => 'Mostly desk-based.', 'examples' => 'Clerical.']]],
        ])->assertRedirect();

        $v2 = Rubric::latestVersion();
        $this->assertSame(2, $v2->version);
        $this->assertSame(20, $v2->data['weights']['a']);
        $this->assertSame('Desk work', $v2->data['a'][0]['label']);
        $this->assertSame('Routine technical or field work', $v2->data['a'][3]['label']); // untouched options kept
        $this->assertSame(25, $v1->fresh()->data['weights']['a']);
    }

    public function test_bad_weights_are_refused_and_nothing_is_saved(): void
    {
        $this->actingAs($this->hr)->put('/iheat/admin/rubric', ['weights' => $this->weights(['e' => 25])])->assertSessionHasErrors('_error'); // totals 95
        $this->actingAs($this->hr)->put('/iheat/admin/rubric', ['weights' => $this->weights(['a' => 20.5, 'e' => 29.5])])->assertSessionHasErrors('_error'); // fractional

        $this->assertSame(1, Rubric::count());
    }

    public function test_a_hr_manager_who_is_not_on_the_roster_lands_on_the_admin_tab(): void
    {
        $this->actingAs($this->hr)->get('/iheat')->assertRedirect('/iheat/admin');
        $this->actingAs($this->member)->get('/iheat')->assertOk(); // roster employee with a seat sees their own assessment page
    }
}

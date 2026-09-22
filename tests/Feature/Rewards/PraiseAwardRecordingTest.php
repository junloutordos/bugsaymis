<?php

namespace Tests\Feature\Rewards;

use App\Models\Permission;
use App\Models\PraiseAwardType;
use App\Models\PraiseNomination;
use App\Models\Reward;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PraiseAwardRecordingTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $role = Role::firstOrCreate(['name' => 'HR']);
        $perm = Permission::firstOrCreate(['name' => 'rewards.manage'], ['module' => 'Rewards', 'description' => 'x']);
        $role->permissions()->syncWithoutDetaching($perm);
        $user = User::factory()->create();
        $user->roles()->attach($role->id);

        return $user;
    }

    private function approvedNomination(): PraiseNomination
    {
        $type = PraiseAwardType::create(['code' => 'TEST', 'name' => 'Test Award']);

        return PraiseNomination::create([
            'award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id,
            'narrative_fields' => [], 'status' => PraiseNomination::STATUS_APPROVED,
        ]);
    }

    public function test_recording_an_award_transitions_nomination_to_awarded(): void
    {
        $admin = $this->admin();
        $nomination = $this->approvedNomination();

        $response = $this->actingAs($admin)->post(route('rewards.awards.store', $nomination), [
            'award_date' => now()->toDateString(), 'incentive_type' => 'certificate',
        ]);

        $response->assertRedirect();
        $this->assertSame(PraiseNomination::STATUS_AWARDED, $nomination->fresh()->status);
        $this->assertDatabaseHas('rewards', ['nomination_id' => $nomination->id, 'incentive_type' => 'certificate']);
    }

    public function test_cannot_award_a_nomination_that_is_not_approved(): void
    {
        $admin = $this->admin();
        $type = PraiseAwardType::create(['code' => 'PENDING', 'name' => 'Pending Award']);
        $nomination = PraiseNomination::create([
            'award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id,
            'narrative_fields' => [], 'status' => PraiseNomination::STATUS_EVALUATED,
        ]);

        $response = $this->actingAs($admin)->post(route('rewards.awards.store', $nomination), [
            'award_date' => now()->toDateString(), 'incentive_type' => 'certificate',
        ]);

        $response->assertSessionHasErrors('nomination');
        $this->assertSame(PraiseNomination::STATUS_EVALUATED, $nomination->fresh()->status);
    }

    public function test_dashboard_counts_nominations_by_status(): void
    {
        $admin = $this->admin();
        $viewPerm = Permission::firstOrCreate(['name' => 'rewards.view'], ['module' => 'Rewards', 'description' => 'x']);
        Role::where('name', 'HR')->first()->permissions()->syncWithoutDetaching($viewPerm);
        $this->approvedNomination();

        $response = $this->actingAs($admin)->get(route('rewards.dashboard'));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page->where('stats.approved', 1));
    }
}

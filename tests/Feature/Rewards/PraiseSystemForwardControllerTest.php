<?php

namespace Tests\Feature\Rewards;

use App\Models\Permission;
use App\Models\PraiseAwardType;
use App\Models\PraiseCommitteeMember;
use App\Models\PraiseNomination;
use App\Models\PraiseSystemForward;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PraiseSystemForwardControllerTest extends TestCase
{
    use RefreshDatabase;

    private function userWithPermission(string $permission): User
    {
        $role = Role::firstOrCreate(['name' => 'HR']);
        $perm = Permission::firstOrCreate(['name' => $permission], ['module' => 'Rewards', 'description' => $permission]);
        $role->permissions()->syncWithoutDetaching($perm);
        $user = User::factory()->create();
        $user->roles()->attach($role->id);

        return $user;
    }

    private function approvedNomination(): PraiseNomination
    {
        $type = PraiseAwardType::create(['code' => 'FORWARD-CTRL-TEST', 'name' => 'Teaching']);

        return PraiseNomination::create(['award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => [], 'status' => PraiseNomination::STATUS_APPROVED]);
    }

    public function test_index_lists_submitted_and_deferred_forwards(): void
    {
        $viewer = $this->userWithPermission('rewards.approve');
        $nomination = $this->approvedNomination();
        $chair = User::factory()->create();
        PraiseCommitteeMember::create(['user_id' => $chair->id, 'level' => 'campus', 'seat' => 'Chair', 'is_chairperson' => true, 'active_from' => now()->subMonth()->toDateString()]);
        $forward = PraiseSystemForward::create(['nomination_id' => $nomination->id, 'forwarded_by' => $chair->id, 'forwarded_at' => now(), 'status' => 'submitted']);

        $response = $this->actingAs($viewer)->get(route('rewards.system-forwards.index'));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page->has('forwards', 1)->where('forwards.0.id', $forward->id));
    }

    public function test_chair_can_forward_a_nomination(): void
    {
        $nomination = $this->approvedNomination();
        $chair = $this->userWithPermission('rewards.approve');
        PraiseCommitteeMember::create(['user_id' => $chair->id, 'level' => 'campus', 'seat' => 'Chair', 'is_chairperson' => true, 'active_from' => now()->subMonth()->toDateString()]);

        $response = $this->actingAs($chair)->post(route('rewards.system-forwards.store', $nomination));

        $response->assertRedirect();
        $this->assertDatabaseHas('praise_system_forwards', ['nomination_id' => $nomination->id, 'forwarded_by' => $chair->id]);
    }

    public function test_system_chair_can_decide_a_forward(): void
    {
        $nomination = $this->approvedNomination();
        $campusChair = User::factory()->create();
        PraiseCommitteeMember::create(['user_id' => $campusChair->id, 'level' => 'campus', 'seat' => 'Chair', 'is_chairperson' => true, 'active_from' => now()->subMonth()->toDateString()]);
        $forward = PraiseSystemForward::create(['nomination_id' => $nomination->id, 'forwarded_by' => $campusChair->id, 'forwarded_at' => now(), 'status' => 'submitted']);
        $systemChair = $this->userWithPermission('rewards.approve');
        PraiseCommitteeMember::create(['user_id' => $systemChair->id, 'level' => 'system', 'seat' => 'System Chair', 'is_chairperson' => true, 'active_from' => now()->subMonth()->toDateString()]);

        $response = $this->actingAs($systemChair)->post(route('rewards.system-forwards.decide', $forward), ['decision' => 'approved', 'remarks' => 'Approved.']);

        $response->assertRedirect();
        $this->assertDatabaseHas('praise_system_forwards', ['id' => $forward->id, 'status' => 'approved']);
    }
}

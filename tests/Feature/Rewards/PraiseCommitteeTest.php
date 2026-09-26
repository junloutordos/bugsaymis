<?php

namespace Tests\Feature\Rewards;

use App\Models\Permission;
use App\Models\PraiseAwardType;
use App\Models\PraiseCommitteeMember;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PraiseCommitteeTest extends TestCase
{
    use RefreshDatabase;

    private function userWithRole(string $roleName): User
    {
        $role = Role::firstOrCreate(['name' => $roleName]);
        $user = User::factory()->create();
        $user->roles()->attach($role->id);

        return $user;
    }

    private function grant(string $roleName, string $permission): void
    {
        $perm = Permission::firstOrCreate(['name' => $permission], ['module' => 'Rewards', 'description' => $permission]);
        Role::firstOrCreate(['name' => $roleName])->permissions()->syncWithoutDetaching($perm);
    }

    public function test_user_model_reports_active_committee_membership_and_chair(): void
    {
        $chair = User::factory()->create();
        $member = User::factory()->create();
        $outsider = User::factory()->create();

        PraiseCommitteeMember::create([
            'user_id' => $chair->id, 'level' => 'campus', 'seat' => 'Campus Director',
            'is_chairperson' => true, 'active_from' => now()->subMonth()->toDateString(),
        ]);
        PraiseCommitteeMember::create([
            'user_id' => $member->id, 'level' => 'campus', 'seat' => 'Head of HR',
            'is_chairperson' => false, 'active_from' => now()->subMonth()->toDateString(),
        ]);

        $this->assertTrue($chair->isPraiseCommitteeMember('campus'));
        $this->assertTrue($chair->isPraiseCommitteeChair('campus'));
        $this->assertTrue($member->isPraiseCommitteeMember('campus'));
        $this->assertFalse($member->isPraiseCommitteeChair('campus'));
        $this->assertFalse($outsider->isPraiseCommitteeMember('campus'));
        $this->assertFalse($chair->isPraiseCommitteeMember('system'));
    }

    public function test_user_with_rewards_committee_manage_can_add_a_member(): void
    {
        $admin = $this->userWithRole('HR');
        $this->grant('HR', 'rewards.committee.manage');
        $nominee = User::factory()->create();

        $response = $this->actingAs($admin)->post(route('rewards.committee.store'), [
            'user_id' => $nominee->id, 'level' => 'campus', 'seat' => 'Head of Budget and Finance',
            'is_chairperson' => false, 'active_from' => now()->toDateString(),
        ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('praise_committee_members', ['user_id' => $nominee->id, 'seat' => 'Head of Budget and Finance']);
    }

    public function test_user_without_rewards_committee_manage_is_forbidden(): void
    {
        $staff = $this->userWithRole('Staff');
        $nominee = User::factory()->create();

        $response = $this->actingAs($staff)->post(route('rewards.committee.store'), [
            'user_id' => $nominee->id, 'level' => 'campus', 'seat' => 'Whoever',
            'active_from' => now()->toDateString(),
        ]);

        $response->assertForbidden();
    }

    public function test_committee_member_can_be_removed(): void
    {
        $admin = $this->userWithRole('HR');
        $this->grant('HR', 'rewards.committee.manage');
        $this->grant('HR', 'rewards.view');
        $member = PraiseCommitteeMember::create([
            'user_id' => User::factory()->create()->id, 'level' => 'campus', 'seat' => 'Employees Association Rep',
            'active_from' => now()->toDateString(),
        ]);

        $response = $this->actingAs($admin)->delete(route('rewards.committee.destroy', $member));

        $response->assertRedirect();
        $this->assertDatabaseMissing('praise_committee_members', ['id' => $member->id]);
    }

    public function test_admin_can_add_a_specialist_committee_seat_scoped_to_an_award_type(): void
    {
        $admin = $this->userWithRole('HR');
        $this->grant('HR', 'rewards.committee.manage');
        $nominee = User::factory()->create();
        $type = PraiseAwardType::create(['code' => 'STI-INNOVATIONS-CT', 'name' => 'STI Innovations']);

        $response = $this->actingAs($admin)->post(route('rewards.committee.store'), [
            'user_id' => $nominee->id, 'level' => 'campus', 'seat' => 'End User Specialist',
            'award_type_id' => $type->id, 'specialist_role' => 'end_user',
            'active_from' => now()->toDateString(),
        ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('praise_committee_members', [
            'user_id' => $nominee->id, 'award_type_id' => $type->id, 'specialist_role' => 'end_user',
        ]);
    }
}

<?php

namespace Tests\Feature\Rewards;

use App\Models\Permission;
use App\Models\PraiseAwardType;
use App\Models\PraiseCommitteeMember;
use App\Models\PraiseNomination;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PraiseApprovalTest extends TestCase
{
    use RefreshDatabase;

    private function userWithPermission(string $permission, string $role = 'HR'): User
    {
        $r = Role::firstOrCreate(['name' => $role]);
        $perm = Permission::firstOrCreate(['name' => $permission], ['module' => 'Rewards', 'description' => $permission]);
        $r->permissions()->syncWithoutDetaching($perm);
        $user = User::factory()->create();
        $user->roles()->attach($r->id);

        return $user;
    }

    private function chairperson(): User
    {
        $user = $this->userWithPermission('rewards.approve');
        PraiseCommitteeMember::create([
            'user_id' => $user->id, 'level' => 'campus', 'seat' => 'Campus Director',
            'is_chairperson' => true, 'active_from' => now()->subMonth()->toDateString(),
        ]);

        return $user;
    }

    private function evaluatedNomination(): PraiseNomination
    {
        $type = PraiseAwardType::create(['code' => 'TEST', 'name' => 'Test Award']);
        $type->criteria()->create(['label' => 'A', 'weight' => 100, 'sort_order' => 1]);

        return PraiseNomination::create([
            'award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id,
            'narrative_fields' => [], 'status' => PraiseNomination::STATUS_EVALUATED,
        ]);
    }

    public function test_chairperson_can_approve_an_evaluated_nomination(): void
    {
        $chair = $this->chairperson();
        $nomination = $this->evaluatedNomination();

        $response = $this->actingAs($chair)->post(route('rewards.approvals.decide', $nomination), [
            'decision' => 'approved', 'remarks' => 'Well deserved.',
        ]);

        $response->assertRedirect();
        $this->assertSame(PraiseNomination::STATUS_APPROVED, $nomination->fresh()->status);
        $this->assertDatabaseHas('recognition_logs', ['nomination_id' => $nomination->id, 'action' => 'approved']);
    }

    public function test_chairperson_can_reject_an_evaluated_nomination(): void
    {
        $chair = $this->chairperson();
        $nomination = $this->evaluatedNomination();

        $this->actingAs($chair)->post(route('rewards.approvals.decide', $nomination), ['decision' => 'rejected']);

        $this->assertSame(PraiseNomination::STATUS_REJECTED, $nomination->fresh()->status);
    }

    public function test_committee_member_who_is_not_chair_cannot_decide(): void
    {
        $member = $this->userWithPermission('rewards.approve');
        PraiseCommitteeMember::create([
            'user_id' => $member->id, 'level' => 'campus', 'seat' => 'Head of Budget', 'is_chairperson' => false,
            'active_from' => now()->subMonth()->toDateString(),
        ]);
        $nomination = $this->evaluatedNomination();

        $response = $this->actingAs($member)->post(route('rewards.approvals.decide', $nomination), ['decision' => 'approved']);

        $response->assertSessionHasErrors('chair');
        $this->assertSame(PraiseNomination::STATUS_EVALUATED, $nomination->fresh()->status);
    }

    public function test_cannot_decide_a_nomination_that_is_not_yet_evaluated(): void
    {
        $chair = $this->chairperson();
        $type = PraiseAwardType::create(['code' => 'TEST2', 'name' => 'Test2']);
        $nomination = PraiseNomination::create([
            'award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id,
            'narrative_fields' => [], 'status' => PraiseNomination::STATUS_SUBMITTED,
        ]);

        $response = $this->actingAs($chair)->post(route('rewards.approvals.decide', $nomination), ['decision' => 'approved']);

        $response->assertSessionHasErrors('status');
    }

    public function test_index_lists_only_evaluated_nominations(): void
    {
        $chair = $this->chairperson();
        $evaluated = $this->evaluatedNomination();
        $submittedType = PraiseAwardType::create(['code' => 'SUB', 'name' => 'Sub']);
        PraiseNomination::create([
            'award_type_id' => $submittedType->id, 'nominated_by' => User::factory()->create()->id,
            'narrative_fields' => [], 'status' => PraiseNomination::STATUS_SUBMITTED,
        ]);

        $response = $this->actingAs($chair)->get(route('rewards.approvals.index'));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page->has('nominations', 1)
            ->where('nominations.0.id', $evaluated->id));
    }
}

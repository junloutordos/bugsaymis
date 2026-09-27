<?php

namespace Tests\Feature\Rewards;

use App\Models\Permission;
use App\Models\PraiseAppeal;
use App\Models\PraiseAwardType;
use App\Models\PraiseCommitteeMember;
use App\Models\PraiseNomination;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PraiseAppealControllerTest extends TestCase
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

    public function test_nominee_can_file_an_appeal_on_their_own_rejected_nomination(): void
    {
        $nominee = $this->userWithPermission('rewards.view');
        $type = PraiseAwardType::create(['code' => 'APPEAL-CTRL-TEST', 'name' => 'Teaching']);
        $nomination = PraiseNomination::create(['award_type_id' => $type->id, 'nominee_id' => $nominee->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => [], 'status' => PraiseNomination::STATUS_REJECTED]);

        $response = $this->actingAs($nominee)->post(route('rewards.appeals.store', $nomination), [
            'scope' => 'campus', 'reason' => 'The decision overlooked recent accomplishments.',
        ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('praise_appeals', ['nomination_id' => $nomination->id, 'filed_by' => $nominee->id]);
    }

    public function test_an_unrelated_user_cannot_file_an_appeal(): void
    {
        $outsider = $this->userWithPermission('rewards.view');
        $type = PraiseAwardType::create(['code' => 'APPEAL-CTRL-TEST2', 'name' => 'Teaching']);
        $nomination = PraiseNomination::create(['award_type_id' => $type->id, 'nominee_id' => User::factory()->create()->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => [], 'status' => PraiseNomination::STATUS_REJECTED]);

        $response = $this->actingAs($outsider)->post(route('rewards.appeals.store', $nomination), [
            'scope' => 'campus', 'reason' => 'Reason.',
        ]);

        $response->assertForbidden();
    }

    public function test_index_lists_pending_appeals(): void
    {
        $viewer = $this->userWithPermission('rewards.approve');
        $type = PraiseAwardType::create(['code' => 'APPEAL-CTRL-TEST3', 'name' => 'Teaching']);
        $nomination = PraiseNomination::create(['award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => [], 'status' => PraiseNomination::STATUS_REJECTED]);
        $appeal = PraiseAppeal::create(['nomination_id' => $nomination->id, 'scope' => 'campus', 'filed_by' => User::factory()->create()->id, 'filed_at' => now(), 'reason' => 'Reason.', 'status' => 'pending']);

        $response = $this->actingAs($viewer)->get(route('rewards.appeals.index'));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page->has('appeals', 1)->where('appeals.0.id', $appeal->id));
    }

    public function test_chair_can_decide_an_appeal(): void
    {
        $type = PraiseAwardType::create(['code' => 'APPEAL-CTRL-TEST4', 'name' => 'Teaching']);
        $nomination = PraiseNomination::create(['award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => [], 'status' => PraiseNomination::STATUS_REJECTED]);
        $appeal = PraiseAppeal::create(['nomination_id' => $nomination->id, 'scope' => 'campus', 'filed_by' => User::factory()->create()->id, 'filed_at' => now(), 'reason' => 'Reason.', 'status' => 'pending']);
        $chair = $this->userWithPermission('rewards.approve');
        PraiseCommitteeMember::create(['user_id' => $chair->id, 'level' => 'campus', 'seat' => 'Chair', 'is_chairperson' => true, 'active_from' => now()->subMonth()->toDateString()]);

        $response = $this->actingAs($chair)->post(route('rewards.appeals.decide', $appeal), ['decision' => 'granted']);

        $response->assertRedirect();
        $this->assertSame(PraiseNomination::STATUS_EVALUATED, $nomination->fresh()->status);
    }
}

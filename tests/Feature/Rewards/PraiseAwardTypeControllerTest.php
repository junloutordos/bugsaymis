<?php

namespace Tests\Feature\Rewards;

use App\Models\Permission;
use App\Models\PraiseAwardType;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PraiseAwardTypeControllerTest extends TestCase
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

    public function test_can_create_an_award_type_with_criteria_summing_to_one_hundred(): void
    {
        $admin = $this->userWithPermission('rewards.manage');

        $response = $this->actingAs($admin)->post(route('rewards.types.store'), [
            'code' => 'NEW-AWARD',
            'name' => 'New Award',
            'scoring_mode' => 'scored',
            'min_evaluators' => 1,
            'criteria' => [
                ['label' => 'Part A', 'weight' => 60],
                ['label' => 'Part B', 'weight' => 40],
            ],
        ]);

        $response->assertRedirect();
        $type = PraiseAwardType::where('code', 'NEW-AWARD')->firstOrFail();
        $this->assertSame(2, $type->criteria()->count());
        $this->assertEquals(100.0, (float) $type->criteria()->sum('weight'));
    }

    public function test_rejects_scored_award_type_whose_criteria_do_not_sum_to_one_hundred(): void
    {
        $admin = $this->userWithPermission('rewards.manage');

        $response = $this->actingAs($admin)->post(route('rewards.types.store'), [
            'code' => 'BAD-AWARD',
            'name' => 'Bad Award',
            'scoring_mode' => 'scored',
            'criteria' => [
                ['label' => 'Part A', 'weight' => 60],
                ['label' => 'Part B', 'weight' => 30],
            ],
        ]);

        $response->assertSessionHasErrors('criteria');
        $this->assertDatabaseMissing('praise_award_types', ['code' => 'BAD-AWARD']);
    }

    public function test_eligibility_only_award_type_needs_no_criteria(): void
    {
        $admin = $this->userWithPermission('rewards.manage');

        $response = $this->actingAs($admin)->post(route('rewards.types.store'), [
            'code' => 'ELIGIBLE-ONLY',
            'name' => 'Eligible Only',
            'scoring_mode' => 'eligibility_only',
            'criteria' => [],
        ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('praise_award_types', ['code' => 'ELIGIBLE-ONLY']);
    }

    public function test_update_replaces_criteria(): void
    {
        $admin = $this->userWithPermission('rewards.manage');
        $type = PraiseAwardType::create(['code' => 'EXISTING', 'name' => 'Existing Award']);
        $type->criteria()->create(['label' => 'Old', 'weight' => 100, 'sort_order' => 1]);

        $response = $this->actingAs($admin)->patch(route('rewards.types.update', $type), [
            'code' => 'EXISTING', 'name' => 'Existing Award', 'scoring_mode' => 'scored',
            'criteria' => [
                ['label' => 'New A', 'weight' => 50],
                ['label' => 'New B', 'weight' => 50],
            ],
        ]);

        $response->assertRedirect();
        $this->assertSame(['New A', 'New B'], $type->fresh()->criteria()->pluck('label')->toArray());
    }

    public function test_user_without_rewards_manage_cannot_create_award_type(): void
    {
        $viewer = $this->userWithPermission('rewards.view');

        $response = $this->actingAs($viewer)->post(route('rewards.types.store'), [
            'code' => 'X', 'name' => 'X', 'scoring_mode' => 'scored', 'criteria' => [['label' => 'A', 'weight' => 100]],
        ]);

        $response->assertForbidden();
    }

    public function test_can_create_a_classification_award_type_with_no_criteria(): void
    {
        $admin = $this->userWithPermission('rewards.manage');

        $response = $this->actingAs($admin)->post(route('rewards.types.store'), [
            'code' => 'CLASS-NEW', 'name' => 'Classification Award', 'scoring_mode' => 'classification',
            'classification_rule' => ['field' => 'h_index', 'bands' => [['min' => 1, 'max' => null, 'label' => 'Qualified']]],
            'criteria' => [],
        ]);

        $response->assertRedirect();
        $type = PraiseAwardType::where('code', 'CLASS-NEW')->firstOrFail();
        $this->assertTrue($type->isClassification());
        $this->assertSame('h_index', $type->classification_rule['field']);
    }

    public function test_update_preserves_sub_criteria_metadata_on_each_criterion(): void
    {
        $admin = $this->userWithPermission('rewards.manage');
        $type = PraiseAwardType::create(['code' => 'TEACH-CT', 'name' => 'Teaching']);

        $response = $this->actingAs($admin)->patch(route('rewards.types.update', $type), [
            'code' => 'TEACH-CT', 'name' => 'Teaching', 'scoring_mode' => 'scored',
            'criteria' => [
                ['label' => 'Leadership', 'weight' => 100, 'sub_criteria' => ['scoring_method' => 'rank_normalized', 'entry_mode' => 'committee_rated']],
            ],
        ]);

        $response->assertRedirect();
        $criterion = $type->fresh()->criteria()->firstOrFail();
        $this->assertSame('rank_normalized', $criterion->scoringMethod());
    }

    public function test_can_set_rater_composition_on_an_award_type(): void
    {
        $admin = $this->userWithPermission('rewards.manage');

        $response = $this->actingAs($admin)->post(route('rewards.types.store'), [
            'code' => 'COMP-NEW', 'name' => 'Composed Award', 'scoring_mode' => 'scored',
            'rater_composition' => ['end_user' => 2, 'tech_specialist' => 1],
            'criteria' => [['label' => 'A', 'weight' => 100]],
        ]);

        $response->assertRedirect();
        // assertEquals, not assertSame: MySQL's JSON storage reorders object keys internally.
        $this->assertEquals(['end_user' => 2, 'tech_specialist' => 1], PraiseAwardType::where('code', 'COMP-NEW')->firstOrFail()->rater_composition);
    }
}

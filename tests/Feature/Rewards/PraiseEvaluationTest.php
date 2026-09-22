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

class PraiseEvaluationTest extends TestCase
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

    private function committeeMember(): User
    {
        $user = $this->userWithPermission('rewards.evaluate');
        PraiseCommitteeMember::create([
            'user_id' => $user->id, 'level' => 'campus', 'seat' => 'Head of HR',
            'active_from' => now()->subMonth()->toDateString(),
        ]);

        return $user;
    }

    private function screenedNomination(int $minEvaluators = 1): PraiseNomination
    {
        $type = PraiseAwardType::create(['code' => 'TEST', 'name' => 'Test Award', 'min_evaluators' => $minEvaluators]);
        $type->criteria()->create(['label' => 'A', 'weight' => 60, 'sort_order' => 1]);
        $type->criteria()->create(['label' => 'B', 'weight' => 40, 'sort_order' => 2]);

        return PraiseNomination::create([
            'award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id,
            'narrative_fields' => [], 'status' => PraiseNomination::STATUS_SCREENED_PASS,
        ])->fresh(['awardType.criteria']);
    }

    public function test_committee_member_scoring_all_criteria_meets_quorum_of_one(): void
    {
        $rater = $this->committeeMember();
        $nomination = $this->screenedNomination(1);
        $criteria = $nomination->awardType->criteria;

        $response = $this->actingAs($rater)->post(route('rewards.evaluations.store', $nomination), [
            'criterion_scores' => [
                ['criterion_id' => $criteria[0]->id, 'score' => 80],
                ['criterion_id' => $criteria[1]->id, 'score' => 90],
            ],
        ]);

        $response->assertRedirect();
        $this->assertSame(PraiseNomination::STATUS_EVALUATED, $nomination->fresh()->status);
        $this->assertDatabaseHas('praise_criterion_scores', ['nomination_id' => $nomination->id, 'criterion_id' => $criteria[0]->id, 'score' => 80]);
    }

    public function test_quorum_of_two_needs_a_second_distinct_rater(): void
    {
        $rater1 = $this->committeeMember();
        $rater2 = $this->committeeMember();
        $nomination = $this->screenedNomination(2);
        $criteria = $nomination->awardType->criteria;

        $this->actingAs($rater1)->post(route('rewards.evaluations.store', $nomination), [
            'criterion_scores' => [
                ['criterion_id' => $criteria[0]->id, 'score' => 80],
                ['criterion_id' => $criteria[1]->id, 'score' => 90],
            ],
        ]);
        $this->assertSame(PraiseNomination::STATUS_UNDER_EVALUATION, $nomination->fresh()->status);

        $this->actingAs($rater2)->post(route('rewards.evaluations.store', $nomination), [
            'criterion_scores' => [
                ['criterion_id' => $criteria[0]->id, 'score' => 70],
                ['criterion_id' => $criteria[1]->id, 'score' => 85],
            ],
        ]);
        $this->assertSame(PraiseNomination::STATUS_EVALUATED, $nomination->fresh()->status);
    }

    public function test_non_committee_member_with_permission_cannot_score(): void
    {
        $notOnCommittee = $this->userWithPermission('rewards.evaluate');
        $nomination = $this->screenedNomination(1);
        $criteria = $nomination->awardType->criteria;

        $response = $this->actingAs($notOnCommittee)->post(route('rewards.evaluations.store', $nomination), [
            'criterion_scores' => [['criterion_id' => $criteria[0]->id, 'score' => 80]],
        ]);

        $response->assertSessionHasErrors('rater');
    }

    public function test_cannot_score_a_nomination_that_is_not_open_for_evaluation(): void
    {
        $rater = $this->committeeMember();
        $type = PraiseAwardType::create(['code' => 'TEST2', 'name' => 'Test2']);
        $criterion = $type->criteria()->create(['label' => 'A', 'weight' => 100, 'sort_order' => 1]);
        $nomination = PraiseNomination::create([
            'award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id,
            'narrative_fields' => [], 'status' => PraiseNomination::STATUS_SUBMITTED,
        ]);

        $response = $this->actingAs($rater)->post(route('rewards.evaluations.store', $nomination), [
            'criterion_scores' => [['criterion_id' => $criterion->id, 'score' => 80]],
        ]);

        $response->assertSessionHasErrors('status');
    }

    public function test_rater_can_resubmit_before_quorum_is_reached(): void
    {
        $rater = $this->committeeMember();
        $nomination = $this->screenedNomination(2);
        $criteria = $nomination->awardType->criteria;

        $this->actingAs($rater)->post(route('rewards.evaluations.store', $nomination), [
            'criterion_scores' => [
                ['criterion_id' => $criteria[0]->id, 'score' => 60],
                ['criterion_id' => $criteria[1]->id, 'score' => 60],
            ],
        ]);
        $this->actingAs($rater)->post(route('rewards.evaluations.store', $nomination), [
            'criterion_scores' => [
                ['criterion_id' => $criteria[0]->id, 'score' => 95],
                ['criterion_id' => $criteria[1]->id, 'score' => 95],
            ],
        ]);

        $this->assertSame(1, \App\Models\PraiseCriterionScore::where('nomination_id', $nomination->id)->where('criterion_id', $criteria[0]->id)->count());
        $this->assertDatabaseHas('praise_criterion_scores', ['nomination_id' => $nomination->id, 'criterion_id' => $criteria[0]->id, 'score' => 95]);
    }
}

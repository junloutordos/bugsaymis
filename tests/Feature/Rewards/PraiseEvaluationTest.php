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

    private function specialistSeat(PraiseAwardType $awardType, ?string $role = null): User
    {
        $user = $this->userWithPermission('rewards.evaluate');
        PraiseCommitteeMember::create([
            'user_id' => $user->id, 'level' => 'campus', 'seat' => 'Specialist',
            'award_type_id' => $awardType->id, 'specialist_role' => $role,
            'active_from' => now()->subMonth()->toDateString(),
        ]);

        return $user;
    }

    public function test_general_committee_member_cannot_score_a_specialist_rated_award(): void
    {
        $generalMember = $this->committeeMember();
        $type = PraiseAwardType::create([
            'code' => 'STI-INN-EVAL-TEST', 'name' => 'STI Innovations',
            'rater_composition' => ['end_user' => 2, 'tech_specialist' => 2, 'ci_admin_expert' => 1],
        ]);
        $criterion = $type->criteria()->create(['label' => 'A', 'weight' => 100, 'sort_order' => 1]);
        $nomination = PraiseNomination::create([
            'award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id,
            'narrative_fields' => [], 'status' => PraiseNomination::STATUS_SCREENED_PASS,
        ]);

        $response = $this->actingAs($generalMember)->post(route('rewards.evaluations.store', $nomination), [
            'criterion_scores' => [['criterion_id' => $criterion->id, 'score' => 80]],
        ]);

        $response->assertSessionHasErrors('rater');
    }

    public function test_specialist_seat_can_score_but_composition_gates_completion(): void
    {
        $type = PraiseAwardType::create([
            'code' => 'STI-INN-EVAL-TEST2', 'name' => 'STI Innovations', 'min_evaluators' => 5,
            'rater_composition' => ['end_user' => 2, 'tech_specialist' => 2, 'ci_admin_expert' => 1],
        ]);
        $criterion = $type->criteria()->create(['label' => 'A', 'weight' => 100, 'sort_order' => 1]);
        $nomination = PraiseNomination::create([
            'award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id,
            'narrative_fields' => [], 'status' => PraiseNomination::STATUS_SCREENED_PASS,
        ]);
        $endUser = $this->specialistSeat($type, 'end_user');

        $response = $this->actingAs($endUser)->post(route('rewards.evaluations.store', $nomination), [
            'criterion_scores' => [['criterion_id' => $criterion->id, 'score' => 80]],
        ]);

        $response->assertRedirect();
        $this->assertSame(PraiseNomination::STATUS_UNDER_EVALUATION, $nomination->fresh()->status);
    }

    public function test_composition_exact_quorum_required_before_evaluated_even_if_headcount_is_met(): void
    {
        $type = PraiseAwardType::create([
            'code' => 'STI-INN-EVAL-TEST3', 'name' => 'STI Innovations', 'min_evaluators' => 3,
            'rater_composition' => ['end_user' => 2, 'tech_specialist' => 1],
        ]);
        $criterion = $type->criteria()->create(['label' => 'A', 'weight' => 100, 'sort_order' => 1]);
        $nomination = PraiseNomination::create([
            'award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id,
            'narrative_fields' => [], 'status' => PraiseNomination::STATUS_SCREENED_PASS,
        ]);

        foreach (range(1, 3) as $i) {
            $rater = $this->specialistSeat($type, 'end_user');
            $this->actingAs($rater)->post(route('rewards.evaluations.store', $nomination), [
                'criterion_scores' => [['criterion_id' => $criterion->id, 'score' => 80]],
            ]);
        }

        // 3 raters scored (headcount met) but all are end_user; composition needs 2 end_user + 1 tech_specialist.
        $this->assertSame(PraiseNomination::STATUS_UNDER_EVALUATION, $nomination->fresh()->status);
    }

    public function test_evaluation_waits_for_manual_entry_criteria_even_after_committee_rated_quorum_is_met(): void
    {
        $type = PraiseAwardType::create(['code' => 'TEACH-MANUAL-EVAL-TEST', 'name' => 'Teaching', 'min_evaluators' => 1]);
        $rated = $type->criteria()->create(['label' => 'Innovations', 'weight' => 90, 'sort_order' => 1]);
        $manual = $type->criteria()->create([
            'label' => 'Level of Education', 'weight' => 10, 'sort_order' => 2,
            'sub_criteria' => ['scoring_method' => 'point_lookup', 'entry_mode' => 'manual_entry'],
        ]);
        $nomination = PraiseNomination::create([
            'award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id,
            'narrative_fields' => [], 'status' => PraiseNomination::STATUS_SCREENED_PASS,
        ]);
        $rater = $this->committeeMember();

        $this->actingAs($rater)->post(route('rewards.evaluations.store', $nomination), [
            'criterion_scores' => [['criterion_id' => $rated->id, 'score' => 80]],
        ]);
        $this->assertSame(PraiseNomination::STATUS_UNDER_EVALUATION, $nomination->fresh()->status);

        $this->actingAs($rater)->post(route('rewards.evaluations.store', $nomination), [
            'criterion_scores' => [['criterion_id' => $manual->id, 'score' => 3]],
        ]);
        $this->assertSame(PraiseNomination::STATUS_EVALUATED, $nomination->fresh()->status);
    }

    public function test_evaluation_panel_exposes_composition_progress_for_specialist_rated_awards(): void
    {
        $type = PraiseAwardType::create([
            'code' => 'STI-INN-PANEL-TEST', 'name' => 'STI Innovations',
            'rater_composition' => ['end_user' => 2, 'tech_specialist' => 1],
        ]);
        $criterion = $type->criteria()->create(['label' => 'A', 'weight' => 100, 'sort_order' => 1]);
        $nomination = PraiseNomination::create([
            'award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id,
            'narrative_fields' => [], 'status' => PraiseNomination::STATUS_SCREENED_PASS,
        ]);
        $endUser = $this->specialistSeat($type, 'end_user');
        \App\Models\PraiseCriterionScore::create(['nomination_id' => $nomination->id, 'criterion_id' => $criterion->id, 'rater_id' => $endUser->id, 'score' => 80]);
        $viewer = $this->userWithPermission('rewards.evaluate');
        PraiseCommitteeMember::create([
            'user_id' => $viewer->id, 'level' => 'campus', 'seat' => 'HR', 'active_from' => now()->subMonth()->toDateString(),
        ]);

        $response = $this->actingAs($viewer)->get(route('rewards.evaluations.panel'));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->where('nominations.0.composition_progress.end_user.complete', 1)
            ->where('nominations.0.composition_progress.end_user.required', 2)
        );
    }
}

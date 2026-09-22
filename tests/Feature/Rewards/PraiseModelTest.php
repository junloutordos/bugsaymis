<?php

namespace Tests\Feature\Rewards;

use App\Models\PraiseAwardCriterion;
use App\Models\PraiseAwardType;
use App\Models\PraiseCommitteeMember;
use App\Models\PraiseCriterionScore;
use App\Models\PraiseNomination;
use App\Models\RecognitionLog;
use App\Models\Reward;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PraiseModelTest extends TestCase
{
    use RefreshDatabase;

    public function test_award_type_orders_criteria_by_sort_order(): void
    {
        $type = PraiseAwardType::create(['code' => 'TEST', 'name' => 'Test Award']);
        PraiseAwardCriterion::create(['award_type_id' => $type->id, 'label' => 'Second', 'weight' => 50, 'sort_order' => 2]);
        PraiseAwardCriterion::create(['award_type_id' => $type->id, 'label' => 'First', 'weight' => 50, 'sort_order' => 1]);

        $this->assertSame(['First', 'Second'], $type->criteria()->pluck('label')->toArray());
        $this->assertFalse($type->isEligibilityOnly());
    }

    public function test_nomination_relates_to_award_type_nominee_and_nominator(): void
    {
        $type = PraiseAwardType::create(['code' => 'TEST', 'name' => 'Test Award']);
        $nominee = User::factory()->create();
        $nominator = User::factory()->create();

        $nomination = PraiseNomination::create([
            'award_type_id' => $type->id,
            'nominee_id' => $nominee->id,
            'nominated_by' => $nominator->id,
            'narrative_fields' => [],
            'status' => PraiseNomination::STATUS_SUBMITTED,
        ]);

        $this->assertTrue($nomination->awardType->is($type));
        $this->assertTrue($nomination->nominee->is($nominee));
        $this->assertTrue($nomination->nominator->is($nominator));
    }

    public function test_nomination_supports_nullable_nominee_for_team_awards(): void
    {
        $type = PraiseAwardType::create(['code' => 'TEAM', 'name' => 'Best Unit', 'category' => 'team']);
        $nominator = User::factory()->create();

        $nomination = PraiseNomination::create([
            'award_type_id' => $type->id,
            'nominated_by' => $nominator->id,
            'team_members' => ['Registrar Office'],
            'narrative_fields' => [],
        ]);

        $this->assertNull($nomination->nominee_id);
        $this->assertSame(['Registrar Office'], $nomination->team_members);
    }

    public function test_criterion_score_relates_to_nomination_criterion_and_rater(): void
    {
        $type = PraiseAwardType::create(['code' => 'TEST', 'name' => 'Test Award']);
        $criterion = PraiseAwardCriterion::create(['award_type_id' => $type->id, 'label' => 'C1', 'weight' => 100, 'sort_order' => 1]);
        $nomination = PraiseNomination::create([
            'award_type_id' => $type->id,
            'nominated_by' => User::factory()->create()->id,
            'narrative_fields' => [],
        ]);
        $rater = User::factory()->create();

        $score = PraiseCriterionScore::create([
            'nomination_id' => $nomination->id,
            'criterion_id' => $criterion->id,
            'rater_id' => $rater->id,
            'score' => 87.5,
        ]);

        $this->assertTrue($score->nomination->is($nomination));
        $this->assertTrue($score->criterion->is($criterion));
        $this->assertTrue($score->rater->is($rater));
    }

    public function test_committee_member_active_at_respects_date_window(): void
    {
        $user = User::factory()->create();
        PraiseCommitteeMember::create([
            'user_id' => $user->id, 'level' => 'campus', 'seat' => 'Campus Director',
            'is_chairperson' => true, 'active_from' => '2026-01-01', 'active_until' => '2026-06-30',
        ]);

        $this->assertTrue($user->is(PraiseCommitteeMember::activeAt('campus', '2026-03-01')->first()->user));
        $this->assertNull(PraiseCommitteeMember::activeAt('campus', '2026-09-01')->first());
    }

    public function test_reward_and_recognition_log_relate_to_praise_nomination(): void
    {
        $type = PraiseAwardType::create(['code' => 'TEST', 'name' => 'Test Award']);
        $nomination = PraiseNomination::create([
            'award_type_id' => $type->id,
            'nominated_by' => User::factory()->create()->id,
            'narrative_fields' => [],
        ]);

        $reward = Reward::create([
            'nomination_id' => $nomination->id, 'award_date' => now()->toDateString(), 'incentive_type' => 'certificate',
        ]);
        $log = RecognitionLog::create([
            'nomination_id' => $nomination->id, 'actor_id' => $nomination->nominated_by,
            'action' => 'submitted', 'status_snapshot' => 'submitted',
        ]);

        $this->assertTrue($reward->nomination->is($nomination));
        $this->assertTrue($log->nomination->is($nomination));
    }
}

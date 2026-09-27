<?php

namespace Tests\Feature\Rewards;

use App\Models\PraiseAwardType;
use App\Models\PraiseNomination;
use App\Models\PraiseSurveyQuestion;
use App\Models\PraiseSurveyRoster;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MySurveysControllerTest extends TestCase
{
    use RefreshDatabase;

    private function pendingRoster(User $respondent): PraiseSurveyRoster
    {
        $type = PraiseAwardType::create(['code' => 'KAGADLINGAN-' . uniqid(), 'name' => 'KaGADlingan', 'min_evaluators' => 1]);
        $criterion = $type->criteria()->create([
            'label' => 'Relevance to GAD Mandate', 'weight' => 100, 'sort_order' => 1,
            'sub_criteria' => ['entry_mode' => 'manual_entry', 'participation_rule' => ['type' => 'all_respondents']],
        ]);
        foreach (range(1, 5) as $i) {
            PraiseSurveyQuestion::create(['criterion_id' => $criterion->id, 'label' => "Q{$i}", 'sort_order' => $i]);
        }
        $nomination = PraiseNomination::create([
            'award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id,
            'narrative_fields' => [], 'status' => PraiseNomination::STATUS_SCREENED_PASS,
        ]);

        return PraiseSurveyRoster::create(['nomination_id' => $nomination->id, 'criterion_id' => $criterion->id, 'respondent_type' => 'user', 'user_id' => $respondent->id]);
    }

    public function test_index_lists_only_this_users_pending_surveys(): void
    {
        $me = User::factory()->create();
        $roster = $this->pendingRoster($me);
        $this->pendingRoster(User::factory()->create());

        $response = $this->actingAs($me)->get(route('rewards.my-surveys.index'));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page->has('surveys', 1)->where('surveys.0.id', $roster->id));
    }

    public function test_cannot_view_another_users_survey(): void
    {
        $me = User::factory()->create();
        $roster = $this->pendingRoster(User::factory()->create());

        $response = $this->actingAs($me)->get(route('rewards.my-surveys.show', $roster));

        $response->assertNotFound();
    }

    public function test_submit_records_a_response(): void
    {
        $me = User::factory()->create();
        $roster = $this->pendingRoster($me);

        $response = $this->actingAs($me)->post(route('rewards.my-surveys.submit', $roster), ['item_scores' => [5, 5, 5, 5, 5]]);

        $response->assertRedirect();
        $this->assertDatabaseHas('praise_criterion_scores', ['nomination_id' => $roster->nomination_id, 'criterion_id' => $roster->criterion_id, 'rater_id' => $me->id]);
    }
}

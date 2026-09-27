<?php

namespace Tests\Feature\Rewards;

use App\Models\PraiseAwardCriterion;
use App\Models\PraiseAwardType;
use App\Models\PraiseCriterionScore;
use App\Models\PraiseNomination;
use App\Models\PraiseSurveyRoster;
use App\Models\User;
use App\Services\Rewards\PraiseWorkflowService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PraiseSurveyResponseTest extends TestCase
{
    use RefreshDatabase;

    private function workflow(): PraiseWorkflowService
    {
        return app(PraiseWorkflowService::class);
    }

    private function seedStudent(): int
    {
        $studentId = random_int(1000000, 9999999);
        DB::table('students')->insert(['id' => $studentId, 'pisaysystemID' => "PS{$studentId}", 'firstname' => 'Test', 'lastname' => 'Student']);

        return $studentId;
    }

    public function test_normalize_likert_average_maps_one_to_five_scale_onto_zero_to_one_hundred(): void
    {
        $this->assertSame(0.0, $this->workflow()->normalizeLikertAverage([1, 1, 1]));
        $this->assertSame(100.0, $this->workflow()->normalizeLikertAverage([5, 5, 5]));
        $this->assertSame(50.0, $this->workflow()->normalizeLikertAverage([3, 3, 3]));
    }

    public function test_student_survey_response_creates_a_score_row_with_no_rater_id(): void
    {
        $type = PraiseAwardType::create(['code' => 'SURVEY-RESP-TEST', 'name' => 'Teaching', 'min_evaluators' => 1]);
        $criterion = PraiseAwardCriterion::create([
            'award_type_id' => $type->id, 'label' => 'Teaching Effectiveness', 'weight' => 15, 'sort_order' => 1,
            'sub_criteria' => ['entry_mode' => 'manual_entry', 'participation_rule' => ['type' => 'percentage', 'value' => 10]],
        ]);
        $nomination = PraiseNomination::create([
            'award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id,
            'narrative_fields' => [], 'status' => PraiseNomination::STATUS_SCREENED_PASS,
        ]);
        $studentId = $this->seedStudent();
        $roster = PraiseSurveyRoster::create(['nomination_id' => $nomination->id, 'criterion_id' => $criterion->id, 'respondent_type' => 'student', 'student_id' => $studentId]);

        $score = $this->workflow()->recordSurveyResponse($roster, [4, 5, 4, 5, 4]);

        $this->assertNull($score->rater_id);
        $this->assertSame($studentId, $score->rater_student_id);
        $this->assertSame([4, 5, 4, 5, 4], $score->item_scores);
        $this->assertEqualsWithDelta(85.0, (float) $score->score, 0.5);
    }

    public function test_student_survey_response_can_advance_nomination_to_evaluated_with_no_named_actor_in_the_log(): void
    {
        $type = PraiseAwardType::create(['code' => 'SURVEY-ADVANCE-TEST', 'name' => 'Teaching', 'min_evaluators' => 0]);
        $criterion = PraiseAwardCriterion::create([
            'award_type_id' => $type->id, 'label' => 'Relevance to GAD Mandate', 'weight' => 100, 'sort_order' => 1,
            'sub_criteria' => ['entry_mode' => 'manual_entry', 'participation_rule' => ['type' => 'all_respondents']],
        ]);
        $nomination = PraiseNomination::create([
            'award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id,
            'narrative_fields' => [], 'status' => PraiseNomination::STATUS_SCREENED_PASS,
        ]);
        $studentId = $this->seedStudent();
        $roster = PraiseSurveyRoster::create(['nomination_id' => $nomination->id, 'criterion_id' => $criterion->id, 'respondent_type' => 'student', 'student_id' => $studentId]);

        $this->workflow()->recordSurveyResponse($roster, [5, 5, 5, 5, 5]);

        $fresh = $nomination->fresh();
        $this->assertSame(PraiseNomination::STATUS_EVALUATED, $fresh->status);
        $this->assertDatabaseHas('recognition_logs', ['nomination_id' => $nomination->id, 'action' => 'evaluated', 'actor_id' => null]);
    }

    public function test_staff_survey_response_logs_the_responding_user_as_actor_when_it_advances_the_nomination(): void
    {
        $type = PraiseAwardType::create(['code' => 'SURVEY-STAFF-TEST', 'name' => 'Teaching', 'min_evaluators' => 0]);
        $criterion = PraiseAwardCriterion::create([
            'award_type_id' => $type->id, 'label' => 'Ethics and Integrity', 'weight' => 100, 'sort_order' => 1,
            'sub_criteria' => ['entry_mode' => 'manual_entry', 'participation_rule' => ['type' => 'all_respondents']],
        ]);
        $nomination = PraiseNomination::create([
            'award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id,
            'narrative_fields' => [], 'status' => PraiseNomination::STATUS_SCREENED_PASS,
        ]);
        $auh = User::factory()->create();
        $roster = PraiseSurveyRoster::create(['nomination_id' => $nomination->id, 'criterion_id' => $criterion->id, 'respondent_type' => 'user', 'user_id' => $auh->id, 'rater_source' => 'teacher_auh']);

        $this->workflow()->recordSurveyResponse($roster, [4, 4, 4, 4, 4]);

        $this->assertSame(PraiseNomination::STATUS_EVALUATED, $nomination->fresh()->status);
        $this->assertDatabaseHas('recognition_logs', ['nomination_id' => $nomination->id, 'action' => 'evaluated', 'actor_id' => $auh->id]);
        $this->assertDatabaseHas('praise_criterion_scores', ['nomination_id' => $nomination->id, 'criterion_id' => $criterion->id, 'rater_id' => $auh->id, 'rater_source' => 'teacher_auh']);
    }

    public function test_cannot_respond_to_a_survey_for_a_nomination_that_is_not_open_for_evaluation(): void
    {
        $type = PraiseAwardType::create(['code' => 'SURVEY-CLOSED-TEST', 'name' => 'Teaching']);
        $criterion = PraiseAwardCriterion::create(['award_type_id' => $type->id, 'label' => 'Teaching Effectiveness', 'weight' => 100, 'sort_order' => 1]);
        $nomination = PraiseNomination::create([
            'award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id,
            'narrative_fields' => [], 'status' => PraiseNomination::STATUS_SUBMITTED,
        ]);
        $studentId = $this->seedStudent();
        $roster = PraiseSurveyRoster::create(['nomination_id' => $nomination->id, 'criterion_id' => $criterion->id, 'respondent_type' => 'student', 'student_id' => $studentId]);

        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $this->workflow()->recordSurveyResponse($roster, [4, 4, 4, 4, 4]);
    }
}

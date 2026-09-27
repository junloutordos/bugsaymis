<?php

namespace Tests\Unit\Rewards;

use App\Models\PraiseAwardCriterion;
use App\Models\PraiseAwardType;
use App\Models\PraiseCommitteeMember;
use App\Models\PraiseCriterionScore;
use App\Models\PraiseNomination;
use App\Models\PraiseSurveyRoster;
use App\Models\User;
use App\Services\Rewards\PraiseScoringService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PraiseScoringServiceTest extends TestCase
{
    use RefreshDatabase;

    private function service(): PraiseScoringService
    {
        return app(PraiseScoringService::class);
    }

    private function nominationWithTwoCriteria(): array
    {
        $type = PraiseAwardType::create(['code' => 'TEST', 'name' => 'Test Award']);
        $c1 = PraiseAwardCriterion::create(['award_type_id' => $type->id, 'label' => 'Achievement', 'weight' => 40, 'sort_order' => 1]);
        $c2 = PraiseAwardCriterion::create(['award_type_id' => $type->id, 'label' => 'Impact', 'weight' => 60, 'sort_order' => 2]);
        $nomination = PraiseNomination::create([
            'award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => [],
        ]);

        return [$nomination, $c1, $c2];
    }

    public function test_criterion_averages_across_multiple_raters(): void
    {
        [$nomination, $c1, $c2] = $this->nominationWithTwoCriteria();
        $rater1 = User::factory()->create();
        $rater2 = User::factory()->create();

        PraiseCriterionScore::create(['nomination_id' => $nomination->id, 'criterion_id' => $c1->id, 'rater_id' => $rater1->id, 'score' => 80]);
        PraiseCriterionScore::create(['nomination_id' => $nomination->id, 'criterion_id' => $c1->id, 'rater_id' => $rater2->id, 'score' => 90]);
        PraiseCriterionScore::create(['nomination_id' => $nomination->id, 'criterion_id' => $c2->id, 'rater_id' => $rater1->id, 'score' => 70]);

        $averages = $this->service()->criterionAverages($nomination);

        $this->assertSame(85.0, $averages[$c1->id]);
        $this->assertSame(70.0, $averages[$c2->id]);
    }

    public function test_weighted_total_combines_criterion_averages_by_weight(): void
    {
        [$nomination, $c1, $c2] = $this->nominationWithTwoCriteria();
        $rater = User::factory()->create();

        PraiseCriterionScore::create(['nomination_id' => $nomination->id, 'criterion_id' => $c1->id, 'rater_id' => $rater->id, 'score' => 80]);
        PraiseCriterionScore::create(['nomination_id' => $nomination->id, 'criterion_id' => $c2->id, 'rater_id' => $rater->id, 'score' => 90]);

        // 80 * 0.40 + 90 * 0.60 = 32 + 54 = 86
        $this->assertSame(86.0, $this->service()->weightedTotal($nomination));
    }

    public function test_weighted_total_treats_unscored_criteria_as_zero(): void
    {
        [$nomination, $c1, $c2] = $this->nominationWithTwoCriteria();
        $rater = User::factory()->create();

        PraiseCriterionScore::create(['nomination_id' => $nomination->id, 'criterion_id' => $c1->id, 'rater_id' => $rater->id, 'score' => 100]);

        // 100 * 0.40 + 0 * 0.60 = 40
        $this->assertSame(40.0, $this->service()->weightedTotal($nomination));
    }

    public function test_distinct_raters_who_scored_all_criteria(): void
    {
        [$nomination, $c1, $c2] = $this->nominationWithTwoCriteria();
        $completeRater = User::factory()->create();
        $partialRater = User::factory()->create();

        PraiseCriterionScore::create(['nomination_id' => $nomination->id, 'criterion_id' => $c1->id, 'rater_id' => $completeRater->id, 'score' => 80]);
        PraiseCriterionScore::create(['nomination_id' => $nomination->id, 'criterion_id' => $c2->id, 'rater_id' => $completeRater->id, 'score' => 90]);
        PraiseCriterionScore::create(['nomination_id' => $nomination->id, 'criterion_id' => $c1->id, 'rater_id' => $partialRater->id, 'score' => 70]);

        $this->assertSame(1, $this->service()->distinctRatersWhoScoredAllCriteria($nomination));
    }

    public function test_distinct_raters_is_zero_for_award_type_with_no_criteria(): void
    {
        $type = PraiseAwardType::create(['code' => 'EMPTY', 'name' => 'No Criteria']);
        $nomination = PraiseNomination::create([
            'award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => [],
        ]);

        $this->assertSame(0, $this->service()->distinctRatersWhoScoredAllCriteria($nomination));
    }

    public function test_classify_returns_the_matching_band_label(): void
    {
        $type = PraiseAwardType::create([
            'code' => 'RI-CLASSIFY-TEST', 'name' => 'Research Impact', 'scoring_mode' => PraiseAwardType::SCORING_CLASSIFICATION,
            'classification_rule' => [
                'field' => 'h_index',
                'bands' => [
                    ['min' => 1, 'max' => 3, 'label' => 'Emerging Researcher'],
                    ['min' => 4, 'max' => 9, 'label' => 'Established Researcher'],
                    ['min' => 10, 'max' => null, 'label' => 'Distinguished Researcher'],
                ],
            ],
        ]);

        $this->assertSame('Emerging Researcher', $this->service()->classify($type, ['h_index' => 2])['tier']);
        $this->assertSame('Established Researcher', $this->service()->classify($type, ['h_index' => 9])['tier']);
        $this->assertSame('Distinguished Researcher', $this->service()->classify($type, ['h_index' => 25])['tier']);
    }

    public function test_classify_returns_null_when_value_is_below_every_band_or_missing(): void
    {
        $type = PraiseAwardType::create([
            'code' => 'RI-CLASSIFY-TEST2', 'name' => 'Research Impact', 'scoring_mode' => PraiseAwardType::SCORING_CLASSIFICATION,
            'classification_rule' => ['field' => 'h_index', 'bands' => [['min' => 1, 'max' => 3, 'label' => 'Emerging Researcher']]],
        ]);

        $this->assertNull($this->service()->classify($type, ['h_index' => 0]));
        $this->assertNull($this->service()->classify($type, []));
    }

    public function test_classify_returns_null_when_award_type_has_no_classification_rule(): void
    {
        $type = PraiseAwardType::create(['code' => 'PLAIN-TEST', 'name' => 'Plain']);

        $this->assertNull($this->service()->classify($type, ['h_index' => 5]));
    }

    public function test_weighted_source_average_blends_student_and_teacher_auh_scores_sixty_forty(): void
    {
        $type = PraiseAwardType::create(['code' => 'TEACH-WSA-TEST', 'name' => 'Teaching']);
        $criterion = PraiseAwardCriterion::create([
            'award_type_id' => $type->id, 'label' => 'Ethics and Integrity', 'weight' => 5, 'sort_order' => 1,
            'sub_criteria' => ['scoring_method' => 'weighted_source_average', 'entry_mode' => 'manual_entry'],
        ]);
        $nomination = PraiseNomination::create(['award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => []]);
        $student1 = User::factory()->create();
        $student2 = User::factory()->create();
        $teacher = User::factory()->create();

        PraiseCriterionScore::create(['nomination_id' => $nomination->id, 'criterion_id' => $criterion->id, 'rater_id' => $student1->id, 'score' => 90, 'rater_source' => 'student']);
        PraiseCriterionScore::create(['nomination_id' => $nomination->id, 'criterion_id' => $criterion->id, 'rater_id' => $student2->id, 'score' => 80, 'rater_source' => 'student']);
        PraiseCriterionScore::create(['nomination_id' => $nomination->id, 'criterion_id' => $criterion->id, 'rater_id' => $teacher->id, 'score' => 70, 'rater_source' => 'teacher_auh']);

        // student avg = 85, teacher avg = 70 -> 85*0.6 + 70*0.4 = 51 + 28 = 79
        $this->assertSame(79.0, $this->service()->weightedSourceAverage($nomination, $criterion));
    }

    public function test_source_average_returns_null_when_no_scores_for_that_source_exist(): void
    {
        $type = PraiseAwardType::create(['code' => 'TEACH-WSA-TEST2', 'name' => 'Teaching']);
        $criterion = PraiseAwardCriterion::create(['award_type_id' => $type->id, 'label' => 'Ethics', 'weight' => 5, 'sort_order' => 1]);
        $nomination = PraiseNomination::create(['award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => []]);

        $this->assertNull($this->service()->sourceAverage($nomination, $criterion->id, 'student'));
    }

    public function test_rank_normalized_contribution_scales_by_cohort_max_within_the_same_period(): void
    {
        $type = PraiseAwardType::create(['code' => 'TEACH-RN-TEST', 'name' => 'Teaching']);
        $criterion = PraiseAwardCriterion::create([
            'award_type_id' => $type->id, 'label' => 'Leadership', 'weight' => 10, 'sort_order' => 1,
            'sub_criteria' => ['scoring_method' => 'rank_normalized'],
        ]);
        $nominee1 = PraiseNomination::create(['award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => [], 'period' => 'CY2026']);
        $nominee2 = PraiseNomination::create(['award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => [], 'period' => 'CY2026']);
        $rater = User::factory()->create();

        PraiseCriterionScore::create(['nomination_id' => $nominee1->id, 'criterion_id' => $criterion->id, 'rater_id' => $rater->id, 'score' => 40]);
        PraiseCriterionScore::create(['nomination_id' => $nominee2->id, 'criterion_id' => $criterion->id, 'rater_id' => $rater->id, 'score' => 80]);

        // nominee1: 40/80 * 10 = 5.0; nominee2 (cohort max): 80/80 * 10 = 10.0
        $this->assertSame(5.0, $this->service()->rankNormalizedContribution($nominee1->fresh(), $criterion));
        $this->assertSame(10.0, $this->service()->rankNormalizedContribution($nominee2->fresh(), $criterion));
    }

    public function test_rank_normalized_contribution_ignores_nominations_from_other_periods(): void
    {
        $type = PraiseAwardType::create(['code' => 'TEACH-RN-TEST2', 'name' => 'Teaching']);
        $criterion = PraiseAwardCriterion::create([
            'award_type_id' => $type->id, 'label' => 'Leadership', 'weight' => 10, 'sort_order' => 1,
            'sub_criteria' => ['scoring_method' => 'rank_normalized'],
        ]);
        $thisPeriod = PraiseNomination::create(['award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => [], 'period' => 'CY2026']);
        $otherPeriod = PraiseNomination::create(['award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => [], 'period' => 'CY2025']);
        $rater = User::factory()->create();

        PraiseCriterionScore::create(['nomination_id' => $thisPeriod->id, 'criterion_id' => $criterion->id, 'rater_id' => $rater->id, 'score' => 40]);
        PraiseCriterionScore::create(['nomination_id' => $otherPeriod->id, 'criterion_id' => $criterion->id, 'rater_id' => $rater->id, 'score' => 100]);

        // thisPeriod is the sole nominee in CY2026, so it IS its own cohort max: 40/40 * 10 = 10.0
        $this->assertSame(10.0, $this->service()->rankNormalizedContribution($thisPeriod->fresh(), $criterion));
    }

    public function test_rank_normalized_contribution_is_zero_when_no_scores_exist_yet(): void
    {
        $type = PraiseAwardType::create(['code' => 'TEACH-RN-TEST3', 'name' => 'Teaching']);
        $criterion = PraiseAwardCriterion::create([
            'award_type_id' => $type->id, 'label' => 'Leadership', 'weight' => 10, 'sort_order' => 1,
            'sub_criteria' => ['scoring_method' => 'rank_normalized'],
        ]);
        $nomination = PraiseNomination::create(['award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => []]);

        $this->assertSame(0.0, $this->service()->rankNormalizedContribution($nomination, $criterion));
    }

    public function test_point_lookup_contribution_scales_the_point_value_out_of_five(): void
    {
        $type = PraiseAwardType::create(['code' => 'TEACH-PL-TEST', 'name' => 'Teaching']);
        $criterion = PraiseAwardCriterion::create([
            'award_type_id' => $type->id, 'label' => 'Level of Education', 'weight' => 5, 'sort_order' => 1,
            'sub_criteria' => ['scoring_method' => 'point_lookup'],
        ]);
        $nomination = PraiseNomination::create(['award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => []]);
        $rater = User::factory()->create();
        PraiseCriterionScore::create(['nomination_id' => $nomination->id, 'criterion_id' => $criterion->id, 'rater_id' => $rater->id, 'score' => 3]);

        // 3/5 * 100 = 60%; 60% of 5% weight = 3.0
        $this->assertSame(3.0, $this->service()->pointLookupContribution($nomination->fresh(), $criterion));
    }

    public function test_weighted_total_dispatches_by_scoring_method_per_criterion(): void
    {
        $type = PraiseAwardType::create(['code' => 'TEACH-MIX-TEST', 'name' => 'Teaching']);
        $plain = PraiseAwardCriterion::create(['award_type_id' => $type->id, 'label' => 'Innovations', 'weight' => 90, 'sort_order' => 1]);
        $ranked = PraiseAwardCriterion::create([
            'award_type_id' => $type->id, 'label' => 'Leadership', 'weight' => 10, 'sort_order' => 2,
            'sub_criteria' => ['scoring_method' => 'rank_normalized'],
        ]);
        $nomination = PraiseNomination::create(['award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => [], 'period' => 'CY2026']);
        $rater = User::factory()->create();
        PraiseCriterionScore::create(['nomination_id' => $nomination->id, 'criterion_id' => $plain->id, 'rater_id' => $rater->id, 'score' => 80]);
        PraiseCriterionScore::create(['nomination_id' => $nomination->id, 'criterion_id' => $ranked->id, 'rater_id' => $rater->id, 'score' => 50]);

        // plain: 80 * 0.90 = 72; ranked (sole nominee is its own max): 50/50 * 10 = 10; total = 82
        $this->assertSame(82.0, $this->service()->weightedTotal($nomination->fresh(['awardType.criteria'])));
    }

    public function test_distinct_raters_who_scored_all_criteria_ignores_manual_entry_criteria(): void
    {
        $type = PraiseAwardType::create(['code' => 'MIX-QUORUM-TEST', 'name' => 'Mix']);
        $committeeRated = PraiseAwardCriterion::create(['award_type_id' => $type->id, 'label' => 'A', 'weight' => 90, 'sort_order' => 1]);
        PraiseAwardCriterion::create([
            'award_type_id' => $type->id, 'label' => 'B', 'weight' => 10, 'sort_order' => 2,
            'sub_criteria' => ['entry_mode' => 'manual_entry'],
        ]);
        $nomination = PraiseNomination::create(['award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => []]);
        $rater = User::factory()->create();
        PraiseCriterionScore::create(['nomination_id' => $nomination->id, 'criterion_id' => $committeeRated->id, 'rater_id' => $rater->id, 'score' => 80]);

        // The rater scored the only committee-rated criterion (the manual_entry one doesn't count against them).
        $this->assertSame(1, $this->service()->distinctRatersWhoScoredAllCriteria($nomination));
    }

    public function test_manual_entry_criteria_complete_requires_at_least_one_score_per_manual_criterion(): void
    {
        $type = PraiseAwardType::create(['code' => 'MIX-MANUAL-TEST', 'name' => 'Mix']);
        $manual = PraiseAwardCriterion::create([
            'award_type_id' => $type->id, 'label' => 'Level of Education', 'weight' => 5, 'sort_order' => 1,
            'sub_criteria' => ['scoring_method' => 'point_lookup', 'entry_mode' => 'manual_entry'],
        ]);
        $nomination = PraiseNomination::create(['award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => []]);

        $this->assertFalse($this->service()->manualEntryCriteriaComplete($nomination));

        PraiseCriterionScore::create(['nomination_id' => $nomination->id, 'criterion_id' => $manual->id, 'rater_id' => User::factory()->create()->id, 'score' => 3]);
        $this->assertTrue($this->service()->manualEntryCriteriaComplete($nomination->fresh()));
    }

    public function test_manual_entry_criteria_complete_requires_both_sources_for_weighted_source_average(): void
    {
        $type = PraiseAwardType::create(['code' => 'MIX-MANUAL-TEST2', 'name' => 'Mix']);
        $ethics = PraiseAwardCriterion::create([
            'award_type_id' => $type->id, 'label' => 'Ethics', 'weight' => 5, 'sort_order' => 1,
            'sub_criteria' => ['scoring_method' => 'weighted_source_average', 'entry_mode' => 'manual_entry'],
        ]);
        $nomination = PraiseNomination::create(['award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => []]);

        $this->assertFalse($this->service()->manualEntryCriteriaComplete($nomination));

        PraiseCriterionScore::create(['nomination_id' => $nomination->id, 'criterion_id' => $ethics->id, 'rater_id' => User::factory()->create()->id, 'score' => 90, 'rater_source' => 'student']);
        $this->assertFalse($this->service()->manualEntryCriteriaComplete($nomination->fresh()));

        PraiseCriterionScore::create(['nomination_id' => $nomination->id, 'criterion_id' => $ethics->id, 'rater_id' => User::factory()->create()->id, 'score' => 80, 'rater_source' => 'teacher_auh']);
        $this->assertTrue($this->service()->manualEntryCriteriaComplete($nomination->fresh()));
    }

    public function test_raters_meeting_composition_reports_progress_per_specialist_role(): void
    {
        $type = PraiseAwardType::create([
            'code' => 'STI-COMP-TEST', 'name' => 'STI Innovations', 'rater_composition' => ['end_user' => 2, 'tech_specialist' => 1],
        ]);
        $criterion = PraiseAwardCriterion::create(['award_type_id' => $type->id, 'label' => 'A', 'weight' => 100, 'sort_order' => 1]);
        $nomination = PraiseNomination::create(['award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => []]);

        $endUser1 = User::factory()->create();
        PraiseCommitteeMember::create([
            'user_id' => $endUser1->id, 'level' => 'campus', 'seat' => 'End User', 'award_type_id' => $type->id,
            'specialist_role' => 'end_user', 'active_from' => now()->subDay()->toDateString(),
        ]);
        PraiseCriterionScore::create(['nomination_id' => $nomination->id, 'criterion_id' => $criterion->id, 'rater_id' => $endUser1->id, 'score' => 80]);

        $result = $this->service()->ratersMeetingComposition($nomination->fresh());

        $this->assertFalse($result['met']);
        $this->assertSame(1, $result['progress']['end_user']['complete']);
        $this->assertSame(2, $result['progress']['end_user']['required']);
        $this->assertSame(0, $result['progress']['tech_specialist']['complete']);
    }

    public function test_raters_meeting_composition_handles_a_single_undifferentiated_role(): void
    {
        $type = PraiseAwardType::create([
            'code' => 'CI-COMP-TEST', 'name' => 'Community Impact', 'rater_composition' => ['community_impact_rater' => 2],
        ]);
        $criterion = PraiseAwardCriterion::create(['award_type_id' => $type->id, 'label' => 'A', 'weight' => 100, 'sort_order' => 1]);
        $nomination = PraiseNomination::create(['award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => []]);

        $rater1 = User::factory()->create();
        $rater2 = User::factory()->create();
        foreach ([$rater1, $rater2] as $rater) {
            PraiseCommitteeMember::create([
                'user_id' => $rater->id, 'level' => 'campus', 'seat' => 'CI Rater', 'award_type_id' => $type->id,
                'specialist_role' => null, 'active_from' => now()->subDay()->toDateString(),
            ]);
        }
        PraiseCriterionScore::create(['nomination_id' => $nomination->id, 'criterion_id' => $criterion->id, 'rater_id' => $rater1->id, 'score' => 80]);
        PraiseCriterionScore::create(['nomination_id' => $nomination->id, 'criterion_id' => $criterion->id, 'rater_id' => $rater2->id, 'score' => 90]);

        $result = $this->service()->ratersMeetingComposition($nomination->fresh());

        $this->assertTrue($result['met']);
        $this->assertSame(2, $result['progress']['community_impact_rater']['complete']);
    }

    private function seedStudent(): int
    {
        $studentId = random_int(1000000, 9999999);
        \Illuminate\Support\Facades\DB::table('students')->insert([
            'id' => $studentId, 'pisaysystemID' => "PS{$studentId}", 'firstname' => 'Test', 'lastname' => 'Student',
        ]);

        return $studentId;
    }

    public function test_roster_progress_reports_total_and_responded_counts(): void
    {
        $type = PraiseAwardType::create(['code' => 'TEACH-ROSTER-TEST', 'name' => 'Teaching']);
        $criterion = PraiseAwardCriterion::create([
            'award_type_id' => $type->id, 'label' => 'Teaching Effectiveness', 'weight' => 15, 'sort_order' => 1,
            'sub_criteria' => ['entry_mode' => 'manual_entry', 'participation_rule' => ['type' => 'percentage', 'value' => 10]],
        ]);
        $nomination = PraiseNomination::create(['award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => []]);

        $student1 = $this->seedStudent();
        $student2 = $this->seedStudent();
        $student3 = $this->seedStudent();
        foreach ([$student1, $student2, $student3] as $sid) {
            PraiseSurveyRoster::create(['nomination_id' => $nomination->id, 'criterion_id' => $criterion->id, 'respondent_type' => 'student', 'student_id' => $sid]);
        }
        PraiseCriterionScore::create(['nomination_id' => $nomination->id, 'criterion_id' => $criterion->id, 'rater_student_id' => $student1, 'score' => 80]);

        $progress = $this->service()->rosterProgress($nomination, $criterion);

        $this->assertSame(3, $progress['total']);
        $this->assertSame(1, $progress['responded']);
    }

    public function test_manual_entry_complete_with_percentage_rule_needs_at_least_ten_percent(): void
    {
        $type = PraiseAwardType::create(['code' => 'TEACH-PCT-TEST', 'name' => 'Teaching']);
        $criterion = PraiseAwardCriterion::create([
            'award_type_id' => $type->id, 'label' => 'Teaching Effectiveness', 'weight' => 15, 'sort_order' => 1,
            'sub_criteria' => ['entry_mode' => 'manual_entry', 'participation_rule' => ['type' => 'percentage', 'value' => 10]],
        ]);
        $nomination = PraiseNomination::create(['award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => []]);

        $studentIds = [];
        foreach (range(1, 20) as $i) {
            $sid = $this->seedStudent();
            $studentIds[] = $sid;
            PraiseSurveyRoster::create(['nomination_id' => $nomination->id, 'criterion_id' => $criterion->id, 'respondent_type' => 'student', 'student_id' => $sid]);
        }

        // 1/20 = 5%, below the 10% floor.
        PraiseCriterionScore::create(['nomination_id' => $nomination->id, 'criterion_id' => $criterion->id, 'rater_student_id' => $studentIds[0], 'score' => 80]);
        $this->assertFalse($this->service()->manualEntryCriteriaComplete($nomination->fresh()));

        // 2/20 = 10%, meets the floor.
        PraiseCriterionScore::create(['nomination_id' => $nomination->id, 'criterion_id' => $criterion->id, 'rater_student_id' => $studentIds[1], 'score' => 90]);
        $this->assertTrue($this->service()->manualEntryCriteriaComplete($nomination->fresh()));
    }

    public function test_manual_entry_complete_with_all_respondents_rule_needs_everyone(): void
    {
        $type = PraiseAwardType::create(['code' => 'KAGAD-ALL-TEST', 'name' => 'KaGADlingan']);
        $criterion = PraiseAwardCriterion::create([
            'award_type_id' => $type->id, 'label' => 'Relevance to GAD Mandate', 'weight' => 30, 'sort_order' => 1,
            'sub_criteria' => ['entry_mode' => 'manual_entry', 'participation_rule' => ['type' => 'all_respondents']],
        ]);
        $nomination = PraiseNomination::create(['award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => []]);
        $rater1 = User::factory()->create();
        $rater2 = User::factory()->create();
        PraiseSurveyRoster::create(['nomination_id' => $nomination->id, 'criterion_id' => $criterion->id, 'respondent_type' => 'user', 'user_id' => $rater1->id]);
        PraiseSurveyRoster::create(['nomination_id' => $nomination->id, 'criterion_id' => $criterion->id, 'respondent_type' => 'user', 'user_id' => $rater2->id]);

        $this->assertFalse($this->service()->manualEntryCriteriaComplete($nomination));

        PraiseCriterionScore::create(['nomination_id' => $nomination->id, 'criterion_id' => $criterion->id, 'rater_id' => $rater1->id, 'score' => 80]);
        $this->assertFalse($this->service()->manualEntryCriteriaComplete($nomination->fresh()));

        PraiseCriterionScore::create(['nomination_id' => $nomination->id, 'criterion_id' => $criterion->id, 'rater_id' => $rater2->id, 'score' => 90]);
        $this->assertTrue($this->service()->manualEntryCriteriaComplete($nomination->fresh()));
    }

    public function test_manual_entry_complete_with_all_respondents_rule_is_false_with_an_empty_roster(): void
    {
        $type = PraiseAwardType::create(['code' => 'KAGAD-EMPTY-TEST', 'name' => 'KaGADlingan']);
        PraiseAwardCriterion::create([
            'award_type_id' => $type->id, 'label' => 'Relevance to GAD Mandate', 'weight' => 30, 'sort_order' => 1,
            'sub_criteria' => ['entry_mode' => 'manual_entry', 'participation_rule' => ['type' => 'all_respondents']],
        ]);
        $nomination = PraiseNomination::create(['award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => []]);

        $this->assertFalse($this->service()->manualEntryCriteriaComplete($nomination));
    }
}

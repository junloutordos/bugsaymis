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

    public function test_committee_member_can_be_scoped_to_a_specialist_seat(): void
    {
        $type = PraiseAwardType::create(['code' => 'STI-INNOVATIONS-MT', 'name' => 'STI Innovations']);
        $user = User::factory()->create();
        PraiseCommitteeMember::create([
            'user_id' => $user->id, 'level' => 'campus', 'seat' => 'STI Specialist',
            'award_type_id' => $type->id, 'specialist_role' => 'end_user',
            'active_from' => now()->subMonth()->toDateString(),
        ]);

        $this->assertTrue($user->isPraiseSpecialistFor($type->id, 'end_user'));
        $this->assertFalse($user->isPraiseSpecialistFor($type->id, 'tech_specialist'));
        $this->assertFalse($user->isPraiseCommitteeMember('campus'));
    }

    public function test_award_type_reports_classification_and_rater_composition(): void
    {
        $classified = PraiseAwardType::create([
            'code' => 'RESEARCH-IMPACT-MT', 'name' => 'Research Impact', 'scoring_mode' => PraiseAwardType::SCORING_CLASSIFICATION,
            'classification_rule' => ['field' => 'h_index', 'bands' => [['min' => 1, 'max' => 3, 'label' => 'Emerging Researcher']]],
        ]);
        $composed = PraiseAwardType::create([
            'code' => 'STI-INNOVATIONS-MT2', 'name' => 'STI Innovations',
            'rater_composition' => ['end_user' => 2, 'tech_specialist' => 2, 'ci_admin_expert' => 1],
        ]);

        $this->assertTrue($classified->isClassification());
        $this->assertFalse($classified->hasRaterComposition());
        $this->assertTrue($composed->hasRaterComposition());
        $this->assertFalse($composed->isClassification());
    }

    public function test_criterion_reports_scoring_method_and_entry_mode_from_sub_criteria(): void
    {
        $type = PraiseAwardType::create(['code' => 'TEACH-MT', 'name' => 'Teaching']);
        $default = PraiseAwardCriterion::create(['award_type_id' => $type->id, 'label' => 'Plain', 'weight' => 50, 'sort_order' => 1]);
        $leaf = PraiseAwardCriterion::create([
            'award_type_id' => $type->id, 'label' => 'Leadership', 'weight' => 10, 'sort_order' => 2,
            'sub_criteria' => ['parent_label' => 'Professional and Personal Qualities', 'scoring_method' => 'rank_normalized', 'entry_mode' => 'committee_rated'],
        ]);

        $this->assertSame('rater_average', $default->scoringMethod());
        $this->assertSame('committee_rated', $default->entryMode());
        $this->assertNull($default->parentLabel());
        $this->assertSame('rank_normalized', $leaf->scoringMethod());
        $this->assertSame('Professional and Personal Qualities', $leaf->parentLabel());
    }

    public function test_criterion_score_can_be_scored_by_a_student_instead_of_a_user(): void
    {
        $type = PraiseAwardType::create(['code' => 'TEACH-STUDENT-MT', 'name' => 'Teaching']);
        $criterion = PraiseAwardCriterion::create(['award_type_id' => $type->id, 'label' => 'Teaching Effectiveness', 'weight' => 15, 'sort_order' => 1]);
        $nomination = PraiseNomination::create(['award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => []]);
        $studentId = random_int(1000000, 9999999);
        \Illuminate\Support\Facades\DB::table('students')->insert(['id' => $studentId, 'pisaysystemID' => "PS{$studentId}", 'firstname' => 'Test', 'lastname' => 'Student']);

        $score = \App\Models\PraiseCriterionScore::create([
            'nomination_id' => $nomination->id, 'criterion_id' => $criterion->id,
            'rater_student_id' => $studentId, 'score' => 84, 'item_scores' => ['q1' => 4, 'q2' => 4],
        ]);

        $this->assertNull($score->rater_id);
        $this->assertSame($studentId, $score->rater_student_id);
        $this->assertSame(['q1' => 4, 'q2' => 4], $score->item_scores);
    }

    public function test_criterion_reports_participation_rule_from_sub_criteria(): void
    {
        $type = PraiseAwardType::create(['code' => 'TEACH-PR-MT', 'name' => 'Teaching']);
        $percentage = PraiseAwardCriterion::create([
            'award_type_id' => $type->id, 'label' => 'Teaching Effectiveness', 'weight' => 15, 'sort_order' => 1,
            'sub_criteria' => ['participation_rule' => ['type' => 'percentage', 'value' => 10]],
        ]);
        $allRespondents = PraiseAwardCriterion::create([
            'award_type_id' => $type->id, 'label' => 'Relevance to GAD Mandate', 'weight' => 30, 'sort_order' => 2,
            'sub_criteria' => ['participation_rule' => ['type' => 'all_respondents']],
        ]);
        $default = PraiseAwardCriterion::create(['award_type_id' => $type->id, 'label' => 'Plain', 'weight' => 55, 'sort_order' => 3]);

        $this->assertSame(['type' => 'percentage', 'value' => 10], $percentage->participationRule());
        $this->assertSame(['type' => 'all_respondents'], $allRespondents->participationRule());
        $this->assertNull($default->participationRule());
    }

    public function test_praise_survey_question_belongs_to_a_criterion_and_can_carry_an_audience_tag(): void
    {
        $type = PraiseAwardType::create(['code' => 'SURVEY-Q-MT', 'name' => 'Teaching']);
        $criterion = PraiseAwardCriterion::create(['award_type_id' => $type->id, 'label' => 'Teaching Effectiveness', 'weight' => 15, 'sort_order' => 1]);

        $question = \App\Models\PraiseSurveyQuestion::create(['criterion_id' => $criterion->id, 'label' => 'Explains lessons clearly', 'sort_order' => 1]);
        $ethicsQuestion = \App\Models\PraiseSurveyQuestion::create(['criterion_id' => $criterion->id, 'label' => 'Is honest', 'audience' => 'teacher_auh', 'sort_order' => 1]);

        $this->assertTrue($question->criterion->is($criterion));
        $this->assertNull($question->audience);
        $this->assertSame('teacher_auh', $ethicsQuestion->audience);
    }

    public function test_praise_survey_roster_relates_to_nomination_criterion_student_and_user(): void
    {
        $type = PraiseAwardType::create(['code' => 'SURVEY-R-MT', 'name' => 'Teaching']);
        $criterion = PraiseAwardCriterion::create(['award_type_id' => $type->id, 'label' => 'Teaching Effectiveness', 'weight' => 15, 'sort_order' => 1]);
        $nomination = PraiseNomination::create(['award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => []]);
        $studentId = random_int(1000000, 9999999);
        \Illuminate\Support\Facades\DB::table('students')->insert(['id' => $studentId, 'pisaysystemID' => "PS{$studentId}", 'firstname' => 'Test', 'lastname' => 'Student']);
        $addedBy = User::factory()->create();

        $roster = \App\Models\PraiseSurveyRoster::create([
            'nomination_id' => $nomination->id, 'criterion_id' => $criterion->id, 'respondent_type' => 'student',
            'student_id' => $studentId, 'added_by' => $addedBy->id,
        ]);

        $this->assertTrue($roster->nomination->is($nomination));
        $this->assertTrue($roster->criterion->is($criterion));
        $this->assertSame($studentId, $roster->student_id);
        $this->assertTrue($roster->addedBy->is($addedBy));
        $this->assertSame('student', $roster->questionsAudience());

        $staffRoster = \App\Models\PraiseSurveyRoster::create([
            'nomination_id' => $nomination->id, 'criterion_id' => $criterion->id, 'respondent_type' => 'user',
            'user_id' => $addedBy->id, 'rater_source' => 'teacher_auh',
        ]);
        $this->assertSame('teacher_auh', $staffRoster->questionsAudience());
    }

    public function test_user_reports_committee_secretariat_status(): void
    {
        $secretariat = User::factory()->create();
        $plainMember = User::factory()->create();
        PraiseCommitteeMember::create([
            'user_id' => $secretariat->id, 'level' => 'campus', 'seat' => 'Secretariat',
            'is_secretariat' => true, 'active_from' => now()->subMonth()->toDateString(),
        ]);
        PraiseCommitteeMember::create([
            'user_id' => $plainMember->id, 'level' => 'campus', 'seat' => 'Member',
            'active_from' => now()->subMonth()->toDateString(),
        ]);

        $this->assertTrue($secretariat->isPraiseCommitteeSecretariat('campus'));
        $this->assertFalse($plainMember->isPraiseCommitteeSecretariat('campus'));
        $this->assertFalse($secretariat->isPraiseCommitteeSecretariat('system'));
    }

    public function test_praise_system_forward_relates_to_nomination_and_users(): void
    {
        $type = PraiseAwardType::create(['code' => 'FORWARD-MT', 'name' => 'Teaching']);
        $nomination = PraiseNomination::create(['award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => []]);
        $forwarder = User::factory()->create();
        $decider = User::factory()->create();

        $forward = \App\Models\PraiseSystemForward::create([
            'nomination_id' => $nomination->id, 'forwarded_by' => $forwarder->id, 'forwarded_at' => now(),
            'status' => 'approved', 'decided_by' => $decider->id, 'decided_at' => now(),
        ]);

        $this->assertTrue($forward->nomination->is($nomination));
        $this->assertTrue($forward->forwardedBy->is($forwarder));
        $this->assertTrue($forward->decidedBy->is($decider));
    }

    public function test_praise_appeal_relates_to_nomination_and_users(): void
    {
        $type = PraiseAwardType::create(['code' => 'APPEAL-MT', 'name' => 'Teaching']);
        $nomination = PraiseNomination::create(['award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => []]);
        $filer = User::factory()->create();

        $appeal = \App\Models\PraiseAppeal::create([
            'nomination_id' => $nomination->id, 'scope' => 'campus', 'filed_by' => $filer->id,
            'filed_at' => now(), 'reason' => 'New evidence was not considered.',
        ]);

        $this->assertTrue($appeal->nomination->is($nomination));
        $this->assertTrue($appeal->filedBy->is($filer));
        $this->assertNull($appeal->decidedBy);
    }
}

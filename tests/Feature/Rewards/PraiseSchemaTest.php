<?php

namespace Tests\Feature\Rewards;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PraiseSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_old_reward_tables_are_gone(): void
    {
        $this->assertFalse(Schema::hasTable('reward_types'));
        $this->assertFalse(Schema::hasTable('reward_nominations'));
        $this->assertFalse(Schema::hasTable('reward_evaluations'));
        $this->assertFalse(Schema::hasTable('reward_approvals'));
    }

    public function test_new_praise_tables_exist_with_expected_columns(): void
    {
        $this->assertTrue(Schema::hasColumns('praise_award_types', [
            'code', 'name', 'level', 'category', 'scoring_mode',
            'min_years_employed', 'min_vs_rating_periods', 'requires_clearance',
            'min_evaluators', 'campus_cash_prize_max', 'is_active',
        ]));
        $this->assertTrue(Schema::hasColumns('praise_award_criteria', ['award_type_id', 'label', 'weight', 'sort_order']));
        $this->assertTrue(Schema::hasColumns('praise_nominations', [
            'award_type_id', 'level', 'nominee_id', 'nominated_by', 'narrative_fields',
            'qualification_snapshot', 'status', 'pdf_path',
        ]));
        $this->assertTrue(Schema::hasColumns('praise_criterion_scores', ['nomination_id', 'criterion_id', 'rater_id', 'score']));
        $this->assertTrue(Schema::hasColumns('praise_committee_members', ['user_id', 'level', 'seat', 'is_chairperson', 'active_from']));
    }

    public function test_praise_committee_members_have_specialist_columns(): void
    {
        $this->assertTrue(Schema::hasColumns('praise_committee_members', ['award_type_id', 'specialist_role']));
    }

    public function test_praise_award_types_have_phase_2_columns(): void
    {
        $this->assertTrue(Schema::hasColumns('praise_award_types', ['rater_composition', 'classification_rule']));
    }

    public function test_scoring_mode_accepts_classification(): void
    {
        $id = DB::table('praise_award_types')->insertGetId([
            'code' => 'CLASS-SCHEMA-TEST', 'name' => 'Classification Test', 'scoring_mode' => 'classification',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->assertDatabaseHas('praise_award_types', ['id' => $id, 'scoring_mode' => 'classification']);
    }

    public function test_praise_nominations_have_extra_fields_column(): void
    {
        $this->assertTrue(Schema::hasColumns('praise_nominations', ['extra_fields']));
    }

    public function test_praise_criterion_scores_have_rater_source_column(): void
    {
        $this->assertTrue(Schema::hasColumns('praise_criterion_scores', ['rater_source']));
    }

    public function test_nominee_id_is_nullable_for_team_awards(): void
    {
        $typeId = DB::table('praise_award_types')->insertGetId([
            'code' => 'TEAM', 'name' => 'Best Unit', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $userId = DB::table('users')->insertGetId([
            'name' => 'Nominator', 'email' => 'nominator@example.com', 'password' => bcrypt('secret'),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $id = DB::table('praise_nominations')->insertGetId([
            'award_type_id' => $typeId, 'nominated_by' => $userId,
            'narrative_fields' => json_encode([]), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->assertDatabaseHas('praise_nominations', ['id' => $id, 'nominee_id' => null]);
    }

    public function test_rewards_and_recognition_logs_fk_reference_praise_nominations(): void
    {
        $typeId = DB::table('praise_award_types')->insertGetId([
            'code' => 'TEST', 'name' => 'Test Award', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $userId = DB::table('users')->insertGetId([
            'name' => 'Test User', 'email' => 'test@example.com', 'password' => bcrypt('secret'),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $nominationId = DB::table('praise_nominations')->insertGetId([
            'award_type_id' => $typeId, 'nominated_by' => $userId,
            'narrative_fields' => json_encode([]), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $rewardId = DB::table('rewards')->insertGetId([
            'nomination_id' => $nominationId, 'award_date' => now()->toDateString(),
            'incentive_type' => 'certificate', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->assertDatabaseHas('rewards', ['id' => $rewardId, 'nomination_id' => $nominationId]);

        $this->expectException(QueryException::class);
        DB::table('rewards')->insert([
            'nomination_id' => 999999, 'award_date' => now()->toDateString(),
            'incentive_type' => 'certificate', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_praise_criterion_scores_have_phase_3_survey_columns(): void
    {
        $this->assertTrue(Schema::hasColumns('praise_criterion_scores', ['rater_student_id', 'item_scores']));
    }

    public function test_rater_id_is_nullable_on_praise_criterion_scores(): void
    {
        $type = DB::table('praise_award_types')->insertGetId([
            'code' => 'RATER-NULL-TEST', 'name' => 'Rater Null Test', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $criterion = DB::table('praise_award_criteria')->insertGetId([
            'award_type_id' => $type, 'label' => 'A', 'weight' => 100, 'sort_order' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $userId = DB::table('users')->insertGetId([
            'name' => 'Nominator', 'email' => 'schema-rater-null@example.com', 'password' => bcrypt('secret'),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $nominationId = DB::table('praise_nominations')->insertGetId([
            'award_type_id' => $type, 'nominated_by' => $userId, 'narrative_fields' => json_encode([]),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $id = DB::table('praise_criterion_scores')->insertGetId([
            'nomination_id' => $nominationId, 'criterion_id' => $criterion, 'rater_id' => null,
            'rater_student_id' => 555, 'score' => 88, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->assertDatabaseHas('praise_criterion_scores', ['id' => $id, 'rater_id' => null, 'rater_student_id' => 555]);
    }

    public function test_praise_survey_questions_table_exists(): void
    {
        $this->assertTrue(Schema::hasColumns('praise_survey_questions', ['criterion_id', 'label', 'sort_order', 'audience']));
    }

    public function test_praise_survey_rosters_table_exists(): void
    {
        $this->assertTrue(Schema::hasColumns('praise_survey_rosters', [
            'nomination_id', 'criterion_id', 'respondent_type', 'student_id', 'user_id', 'rater_source', 'added_by',
        ]));
    }

    public function test_praise_system_forwards_table_exists(): void
    {
        $this->assertTrue(Schema::hasColumns('praise_system_forwards', [
            'nomination_id', 'forwarded_by', 'forwarded_at', 'status', 'decided_by', 'decided_at', 'remarks',
        ]));
    }

    public function test_praise_appeals_table_exists(): void
    {
        $this->assertTrue(Schema::hasColumns('praise_appeals', [
            'nomination_id', 'scope', 'filed_by', 'filed_at', 'reason', 'status', 'decided_by', 'decided_at', 'decision_remarks',
        ]));
    }

    public function test_a_nomination_can_only_be_forwarded_once(): void
    {
        $type = DB::table('praise_award_types')->insertGetId([
            'code' => 'FORWARD-UNIQUE-TEST', 'name' => 'Forward Unique Test', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $userId = DB::table('users')->insertGetId([
            'name' => 'Forwarder', 'email' => 'forward-unique-test@example.com', 'password' => bcrypt('secret'),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $nominationId = DB::table('praise_nominations')->insertGetId([
            'award_type_id' => $type, 'nominated_by' => $userId, 'narrative_fields' => json_encode([]),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('praise_system_forwards')->insert([
            'nomination_id' => $nominationId, 'forwarded_by' => $userId, 'forwarded_at' => now(),
            'status' => 'submitted', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->expectException(QueryException::class);
        DB::table('praise_system_forwards')->insert([
            'nomination_id' => $nominationId, 'forwarded_by' => $userId, 'forwarded_at' => now(),
            'status' => 'submitted', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}

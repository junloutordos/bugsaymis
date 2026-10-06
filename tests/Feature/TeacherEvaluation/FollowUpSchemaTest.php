<?php

namespace Tests\Feature\TeacherEvaluation;

use App\Models\Role;
use App\Models\TeacherEvaluation\Conference;
use App\Models\TeacherEvaluation\ImprovementPlan;
use Database\Seeders\TeacherEvaluationPermissionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\Support\CreatesTeacherEvaluationFixtures;
use Tests\TestCase;

class FollowUpSchemaTest extends TestCase
{
    use RefreshDatabase, CreatesTeacherEvaluationFixtures;

    public function test_followup_tables_exist_with_the_expected_columns(): void
    {
        $expect = [
            'teacher_eval_conferences' => ['period_id', 'teacher_id', 'auh_id', 'status', 'scheduled_at', 'venue', 'held_at', 'conducted_by', 'notes', 'teacher_ack_at', 'teacher_comment', 'last_reminded_on'],
            'teacher_eval_improvement_plans' => ['period_id', 'teacher_id', 'auh_id', 'status', 'return_note', 'teacher_agreed_at', 'auh_confirmed_at', 'auh_confirmed_by', 'chief_approved_at', 'chief_approved_by', 'completed_at', 'last_reminded_on'],
            'teacher_eval_plan_actions' => ['plan_id', 'section_id', 'focus', 'action', 'timeline', 'due_date', 'status', 'progress_note', 'completed_at', 'updated_by', 'last_reminded_on'],
            'teacher_eval_filings' => ['period_id', 'file_code', 'filed_at', 'filed_by', 'incomplete_count', 'version', 'packet_s3_key', 'scan_s3_key', 'hr_notified_at', 'hr_recipient_count'],
            'teacher_eval_reminder_runs' => ['ran_at', 'sent_count'],
        ];
        foreach ($expect as $table => $columns) {
            $this->assertTrue(Schema::hasTable($table), "$table missing");
            foreach ($columns as $column) {
                $this->assertTrue(Schema::hasColumn($table, $column), "$table.$column missing");
            }
        }
    }

    public function test_one_conference_and_one_plan_per_teacher_per_period(): void
    {
        $period = $this->period();
        $teacher = $this->teacher();
        Conference::create(['period_id' => $period->id, 'teacher_id' => $teacher->id, 'status' => 'to_schedule']);
        ImprovementPlan::create(['period_id' => $period->id, 'teacher_id' => $teacher->id, 'status' => 'draft']);

        $this->expectException(QueryException::class);
        Conference::create(['period_id' => $period->id, 'teacher_id' => $teacher->id, 'status' => 'to_schedule']);
    }

    public function test_plan_uniqueness_is_enforced_too(): void
    {
        $period = $this->period();
        $teacher = $this->teacher();
        ImprovementPlan::create(['period_id' => $period->id, 'teacher_id' => $teacher->id, 'status' => 'draft']);

        $this->expectException(QueryException::class);
        ImprovementPlan::create(['period_id' => $period->id, 'teacher_id' => $teacher->id, 'status' => 'draft']);
    }

    public function test_seeder_grants_plan_to_auh_and_view_filing_to_hr_only(): void
    {
        foreach (['Administrator', 'AUH', 'HR', 'CID Chief', 'Faculty'] as $name) {
            Role::firstOrCreate(['name' => $name]);
        }

        $this->seed(TeacherEvaluationPermissionSeeder::class);
        $perms = fn (string $role) => Role::where('name', $role)->first()->permissions()->pluck('name')->all();

        $this->assertContains('cid.teacher-eval.plan', $perms('AUH'));
        $this->assertContains('cid.teacher-eval.view-unit', $perms('AUH'));
        $this->assertContains('cid.teacher-eval.view-filing', $perms('HR'));
        $this->assertContains('cid.teacher-eval.view-filing', $perms('CID Chief'));
        $this->assertNotContains('cid.teacher-eval.plan', $perms('Faculty'));
        $this->assertNotContains('cid.teacher-eval.view-filing', $perms('Faculty'));
        $this->assertNotContains('cid.teacher-eval.plan', $perms('HR'));
    }

    public function test_user_with_role_helper_grants_the_role_and_permissions(): void
    {
        $chief = $this->userWithRole('CID Chief', ['cid.teacher-eval.manage']);

        $this->assertTrue($chief->hasAnyRole(['CID Chief']));
        $this->assertTrue($chief->hasPermission('cid.teacher-eval.manage'));
        $this->assertSame('active', $chief->status);
    }
}

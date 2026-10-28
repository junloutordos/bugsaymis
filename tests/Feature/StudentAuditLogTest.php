<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\Student;
use App\Models\StudentAttendance\ParentContact;
use App\Models\StudentAuditLog;
use App\Models\StudentCredential;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class StudentAuditLogTest extends TestCase
{
    use RefreshDatabase;

    private function student(): Student
    {
        $id = DB::table('students')->insertGetId([
            'lastname' => 'Aguilera', 'firstname' => 'Nicole', 'batch' => '2029',
            'pisaysystemID' => '13-2023-031', 'student_email' => 'naguilera2029@crc.pshs.edu.ph', 'status' => 'Enrolled',
        ]);

        return Student::find($id);
    }

    private function parent(): ParentContact
    {
        return ParentContact::create([
            'name' => 'Maria Santos', 'email' => 'maria@example.com', 'password' => Hash::make('password123'), 'status' => 'active',
        ]);
    }

    public function test_successful_parent_sign_in_is_logged_without_the_password_or_token(): void
    {
        $this->parent();

        $this->postJson(route('mobile.login'), ['email' => 'maria@example.com', 'password' => 'password123', 'device_name' => 'Pixel 8'])->assertOk();

        $log = StudentAuditLog::firstOrFail();
        $this->assertSame(['parent', 'auth', 'auth.login', 'success', 'atlasgo'], [$log->actor_type, $log->category, $log->action, $log->outcome, $log->channel]);
        $this->assertSame('maria@example.com', $log->actor_email);
        $this->assertSame('Maria Santos', $log->actor_name);
        $this->assertStringNotContainsString('password123', json_encode($log->toArray()));
    }

    public function test_failed_sign_in_is_logged_as_guest_with_the_email_tried(): void
    {
        $this->parent();

        $this->postJson(route('mobile.login'), ['email' => 'maria@example.com', 'password' => 'wrong', 'device_name' => 'Pixel 8'])->assertStatus(422);

        $log = StudentAuditLog::firstOrFail();
        $this->assertSame(['guest', 'failed', 'maria@example.com'], [$log->actor_type, $log->outcome, $log->actor_email]);
    }

    public function test_student_sign_in_records_the_student_and_pisay_id(): void
    {
        $student = $this->student();
        StudentCredential::create(['student_id' => $student->id, 'email' => 'naguilera2029@crc.pshs.edu.ph', 'password' => Hash::make('password123'), 'status' => 'active']);

        $this->postJson(route('mobile.login'), ['email' => 'naguilera2029@crc.pshs.edu.ph', 'password' => 'password123', 'device_name' => 'Pixel 8'])->assertOk();

        $log = StudentAuditLog::firstOrFail();
        $this->assertSame(['student', $student->id, '13-2023-031'], [$log->actor_type, $log->actor_id, $log->pisaysystem_id]);
    }

    public function test_atlasgo_reads_and_writes_are_logged_and_heartbeats_are_not(): void
    {
        $student = $this->student();
        Sanctum::actingAs($student, ['mobile']);

        $this->putJson(route('mobile.fcm-token'), ['fcm_token' => 'abc']);
        $this->assertSame(0, StudentAuditLog::count());

        $this->getJson(route('mobile.student.grades'));
        $this->assertDatabaseHas('student_audit_logs', ['action' => 'student.grades', 'category' => 'read', 'actor_type' => 'student', 'pisaysystem_id' => '13-2023-031']);

        $this->deleteJson(route('mobile.logout'))->assertOk();
        $this->assertDatabaseHas('student_audit_logs', ['action' => 'logout', 'category' => 'auth', 'actor_type' => 'student']);
    }

    public function test_parent_viewing_a_childs_grades_records_which_child(): void
    {
        $student = $this->student();
        $parent = $this->parent();
        Sanctum::actingAs($parent, ['mobile']);

        $this->getJson(route('mobile.students.grades', ['studentId' => $student->id]));

        $log = StudentAuditLog::where('action', 'students.grades')->firstOrFail();
        $this->assertSame(['parent', $parent->id, '13-2023-031', 'read'], [$log->actor_type, $log->actor_id, $log->pisaysystem_id, $log->category]);
    }

    public function test_portal_writes_record_field_names_never_values(): void
    {
        $student = $this->student();
        $this->withSession(['student_pisaysystemID' => $student->pisaysystemID, 'student_name' => 'Aguilera, Nicole', 'student_grade_level' => 10]);

        $this->post(route('student-portal.profile.save', 'career'), ['dream_job' => 'Astronaut-secret-value']);

        $log = StudentAuditLog::where('action', 'profile.save')->firstOrFail();
        $this->assertSame(['student', 'portal', 'write', 'Aguilera, Nicole'], [$log->actor_type, $log->channel, $log->category, $log->actor_name]);
        $this->assertSame(['dream_job'], $log->new_values['fields']);
        $this->assertStringNotContainsString('Astronaut-secret-value', json_encode($log->toArray()));
    }

    public function test_portal_logout_is_logged(): void
    {
        $student = $this->student();
        $this->withSession(['student_pisaysystemID' => $student->pisaysystemID, 'student_name' => 'Aguilera, Nicole']);

        $this->post(route('student-portal.logout'));

        $this->assertDatabaseHas('student_audit_logs', ['action' => 'auth.logout', 'actor_type' => 'student', 'pisaysystem_id' => '13-2023-031']);
    }

    public function test_student_audit_rows_are_not_duplicated_into_the_main_audit_log(): void
    {
        $this->parent();

        $this->postJson(route('mobile.login'), ['email' => 'maria@example.com', 'password' => 'password123', 'device_name' => 'Pixel 8'])->assertOk();

        $this->assertSame(1, StudentAuditLog::count());
        $this->assertSame(0, DB::table('audit_logs')->where('auditable_type', StudentAuditLog::class)->count());
    }

    public function test_models_created_by_a_student_or_parent_are_not_attributed_to_an_employee(): void
    {
        $employee = User::factory()->create();
        $parent = ParentContact::create([
            'id' => $employee->id, 'name' => 'Maria Santos', 'email' => 'maria@example.com', 'password' => Hash::make('password123'), 'status' => 'active',
        ]);
        Sanctum::actingAs($parent);

        \App\Services\AuditLogger::log(['action' => 'probe']);

        $this->assertNull(DB::table('audit_logs')->where('action', 'probe')->value('user_id'));

        $this->actingAs($employee);
        \App\Services\AuditLogger::log(['action' => 'probe_employee']);

        $this->assertSame($employee->id, (int) DB::table('audit_logs')->where('action', 'probe_employee')->value('user_id'));
    }

    public function test_rows_cannot_be_edited_or_deleted(): void
    {
        $log = StudentAuditLog::create(['actor_type' => 'guest', 'channel' => 'portal', 'category' => 'auth', 'action' => 'auth.login']);

        try {
            $log->update(['action' => 'x']);
            $this->fail('update should throw');
        } catch (\LogicException) {
        }
        try {
            $log->delete();
            $this->fail('delete should throw');
        } catch (\LogicException) {
        }
        $this->assertSame('auth.login', $log->fresh()->action);
    }

    public function test_viewer_is_administrator_only(): void
    {
        StudentAuditLog::create(['actor_type' => 'parent', 'actor_name' => 'Maria Santos', 'channel' => 'atlasgo', 'category' => 'read', 'action' => 'students.grades']);

        $faculty = User::factory()->create();
        $faculty->roles()->attach(Role::firstOrCreate(['name' => 'Faculty'])->id);
        $this->actingAs($faculty)->get(route('reports.student_audit_logs'))->assertForbidden();

        $admin = User::factory()->create();
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'Administrator'])->id);
        $this->actingAs($admin)->get(route('reports.student_audit_logs'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('Reports/StudentAuditLogs/Index')->where('pagination.total', 1)->where('entries.0.what', 'viewed grades'));
    }

    public function test_csv_export_neutralises_formula_cells_and_non_email_attempts_are_not_stored(): void
    {
        $this->postJson(route('mobile.login'), ['email' => '=HYPERLINK("http://x")', 'password' => 'x', 'device_name' => 'd']);
        $this->assertNull(StudentAuditLog::firstOrFail()->actor_email);

        StudentAuditLog::create(['actor_type' => 'parent', 'actor_name' => '=cmd|calc', 'channel' => 'atlasgo', 'category' => 'read', 'action' => 'students.grades', 'user_agent' => '+SUM(1)']);
        $admin = User::factory()->create();
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'Administrator'])->id);

        $csv = $this->actingAs($admin)->get(route('reports.student_audit_logs', ['export' => 'csv']))->streamedContent();

        $this->assertStringContainsString("'=cmd|calc", $csv);
        $this->assertStringContainsString("'+SUM(1)", $csv);
        $this->assertStringNotContainsString(',=cmd|calc', $csv);
    }
}

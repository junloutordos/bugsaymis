<?php

namespace Tests\Feature\Students;

use App\Models\FacultyLoading\SchoolYear;
use App\Models\FacultyLoading\Section;
use App\Models\Permission;
use App\Models\Registrar\StudentEnrollment;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class WithdrawStudentTest extends TestCase
{
    use RefreshDatabase;

    private SchoolYear $schoolYear;
    private Section $section;

    protected function setUp(): void
    {
        parent::setUp();

        $this->schoolYear = SchoolYear::create([
            'name' => '2026-2027', 'start_date' => '2026-07-01', 'end_date' => '2027-06-30',
            'is_current' => true, 'status' => 'active',
        ]);
        $this->section = Section::create([
            'levelid' => 7, 'sectionname' => 'Lithium', 'syid' => 2026,
            'school_year_id' => $this->schoolYear->id, 'capacity' => 30, 'is_active' => true,
        ]);
    }

    public function test_manager_can_withdraw_an_actively_sectioned_student(): void
    {
        $studentId = $this->makeStudent('Reyes', 'Ana');
        $enrollment = StudentEnrollment::create([
            'student_id' => $studentId, 'school_year_id' => $this->schoolYear->id,
            'section_id' => $this->section->id, 'grade_level' => 7, 'enrollment_type' => 'returning',
            'status' => 'enrolled', 'enrollment_date' => '2026-07-20',
        ]);

        $this->actingAs($this->userWithPermission('students.enrollment.manage'))
            ->post(route('students.withdraw', $studentId), [
                'reason' => 'transferred', 'reason_detail' => null,
                'effective_date' => '2026-10-01',
                'deactivate_class_records' => false,
                'revoke_portal_access' => false,
                'suspend_workspace' => false,
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $freshEnrollment = $enrollment->fresh();
        $this->assertSame('withdrawn', $freshEnrollment->status);
        $this->assertStringContainsString('2026-10-01', $freshEnrollment->notes);
        $this->assertStringContainsString('transferred', strtolower($freshEnrollment->notes));

        $this->assertSame('Withdrawn', DB::table('students')->where('id', $studentId)->value('status'));
    }

    public function test_other_reason_requires_a_detail(): void
    {
        $studentId = $this->makeStudent('Reyes', 'Ana');
        StudentEnrollment::create([
            'student_id' => $studentId, 'school_year_id' => $this->schoolYear->id,
            'section_id' => $this->section->id, 'grade_level' => 7, 'enrollment_type' => 'returning',
            'status' => 'enrolled', 'enrollment_date' => '2026-07-20',
        ]);

        $this->actingAs($this->userWithPermission('students.enrollment.manage'))
            ->post(route('students.withdraw', $studentId), [
                'reason' => 'other', 'reason_detail' => '',
                'effective_date' => '2026-10-01',
                'deactivate_class_records' => false, 'revoke_portal_access' => false, 'suspend_workspace' => false,
            ])
            ->assertSessionHasErrors('reason_detail');
    }

    public function test_cannot_withdraw_a_student_with_no_current_enrollment(): void
    {
        $studentId = $this->makeStudent('Reyes', 'Ana');

        $this->actingAs($this->userWithPermission('students.enrollment.manage'))
            ->post(route('students.withdraw', $studentId), [
                'reason' => 'transferred', 'effective_date' => '2026-10-01',
                'deactivate_class_records' => false, 'revoke_portal_access' => false, 'suspend_workspace' => false,
            ])
            ->assertSessionHasErrors();
    }

    public function test_cannot_withdraw_a_student_with_no_section(): void
    {
        $studentId = $this->makeStudent('Reyes', 'Ana');
        StudentEnrollment::create([
            'student_id' => $studentId, 'school_year_id' => $this->schoolYear->id,
            'section_id' => null, 'grade_level' => 7, 'enrollment_type' => 'returning',
            'status' => 'enrolled', 'enrollment_date' => '2026-07-20',
        ]);

        $this->actingAs($this->userWithPermission('students.enrollment.manage'))
            ->post(route('students.withdraw', $studentId), [
                'reason' => 'transferred', 'effective_date' => '2026-10-01',
                'deactivate_class_records' => false, 'revoke_portal_access' => false, 'suspend_workspace' => false,
            ])
            ->assertSessionHasErrors();
    }

    public function test_view_only_user_cannot_withdraw_a_student(): void
    {
        $studentId = $this->makeStudent('Reyes', 'Ana');
        $enrollment = StudentEnrollment::create([
            'student_id' => $studentId, 'school_year_id' => $this->schoolYear->id,
            'section_id' => $this->section->id, 'grade_level' => 7, 'enrollment_type' => 'returning',
            'status' => 'enrolled', 'enrollment_date' => '2026-07-20',
        ]);

        $this->actingAs($this->userWithPermission('students.enrollment.view'))
            ->post(route('students.withdraw', $studentId), [
                'reason' => 'transferred', 'effective_date' => '2026-10-01',
                'deactivate_class_records' => false, 'revoke_portal_access' => false, 'suspend_workspace' => false,
            ])
            ->assertForbidden();

        $this->assertSame('enrolled', $enrollment->fresh()->status);
    }

    private function makeStudent(string $lastName, string $firstName): int
    {
        return DB::table('students')->insertGetId([
            'lastname' => $lastName, 'firstname' => $firstName, 'middlename' => null,
            'sex' => 'Female', 'status' => 'active',
        ]);
    }

    private function userWithPermission(string $permissionName): User
    {
        $permission = Permission::firstOrCreate(
            ['name' => $permissionName],
            ['module' => 'Registrar', 'description' => $permissionName],
        );
        $role = Role::create(['name' => 'Withdraw Test '.uniqid()]);
        $role->permissions()->attach($permission);
        $user = User::factory()->create(['email_verified_at' => now()]);
        $user->roles()->attach($role);

        return $user;
    }
}

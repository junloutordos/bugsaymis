<?php

namespace Tests\Feature\Students;

use App\Models\FacultyLoading\SchoolYear;
use App\Models\FacultyLoading\Section;
use App\Models\Permission;
use App\Models\Registrar\StudentEnrollment;
use App\Models\Role;
use App\Models\User;
use App\Services\GoogleWorkspaceDirectoryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\TestCase;

class WithdrawStudentWorkspaceSuspensionTest extends TestCase
{
    use RefreshDatabase;

    public function test_suspend_workspace_flag_suspends_the_students_workspace_account(): void
    {
        $mock = Mockery::mock(GoogleWorkspaceDirectoryService::class);
        $mock->shouldReceive('setSuspended')->once()->with('ana.reyes@crc.pshs.edu.ph', true);
        $this->app->instance(GoogleWorkspaceDirectoryService::class, $mock);

        [$studentId, $schoolYear, $section] = $this->makeEnrolledStudent('ana.reyes@crc.pshs.edu.ph');

        $this->actingAs($this->userWithPermission())
            ->post(route('students.withdraw', $studentId), [
                'reason' => 'transferred', 'effective_date' => '2026-10-01',
                'deactivate_class_records' => false, 'revoke_portal_access' => false, 'suspend_workspace' => true,
            ])
            ->assertSessionHasNoErrors();
    }

    public function test_suspension_is_skipped_when_the_student_has_no_official_domain_email(): void
    {
        $mock = Mockery::mock(GoogleWorkspaceDirectoryService::class);
        $mock->shouldNotReceive('setSuspended');
        $this->app->instance(GoogleWorkspaceDirectoryService::class, $mock);

        [$studentId] = $this->makeEnrolledStudent('personal@gmail.com');

        $this->actingAs($this->userWithPermission())
            ->post(route('students.withdraw', $studentId), [
                'reason' => 'transferred', 'effective_date' => '2026-10-01',
                'deactivate_class_records' => false, 'revoke_portal_access' => false, 'suspend_workspace' => true,
            ])
            ->assertSessionHasNoErrors();
    }

    public function test_workspace_suspension_flag_off_never_calls_the_directory_service(): void
    {
        $mock = Mockery::mock(GoogleWorkspaceDirectoryService::class);
        $mock->shouldNotReceive('setSuspended');
        $this->app->instance(GoogleWorkspaceDirectoryService::class, $mock);

        [$studentId] = $this->makeEnrolledStudent('ana.reyes@crc.pshs.edu.ph');

        $this->actingAs($this->userWithPermission())
            ->post(route('students.withdraw', $studentId), [
                'reason' => 'transferred', 'effective_date' => '2026-10-01',
                'deactivate_class_records' => false, 'revoke_portal_access' => false, 'suspend_workspace' => false,
            ])
            ->assertSessionHasNoErrors();
    }

    private function makeEnrolledStudent(string $email): array
    {
        $schoolYear = SchoolYear::create([
            'name' => '2026-2027', 'start_date' => '2026-07-01', 'end_date' => '2027-06-30',
            'is_current' => true, 'status' => 'active',
        ]);
        $section = Section::create([
            'levelid' => 7, 'sectionname' => 'Lithium', 'syid' => 2026,
            'school_year_id' => $schoolYear->id, 'capacity' => 30, 'is_active' => true,
        ]);
        $studentId = DB::table('students')->insertGetId([
            'lastname' => 'Reyes', 'firstname' => 'Ana', 'sex' => 'Female', 'status' => 'active',
            'student_email' => $email,
        ]);
        StudentEnrollment::create([
            'student_id' => $studentId, 'school_year_id' => $schoolYear->id,
            'section_id' => $section->id, 'grade_level' => 7, 'enrollment_type' => 'returning',
            'status' => 'enrolled', 'enrollment_date' => '2026-07-20',
        ]);

        return [$studentId, $schoolYear, $section];
    }

    private function userWithPermission(): User
    {
        $permission = Permission::firstOrCreate(
            ['name' => 'students.enrollment.manage'],
            ['module' => 'Registrar', 'description' => 'students.enrollment.manage'],
        );
        $role = Role::create(['name' => 'Withdraw Workspace Test '.uniqid()]);
        $role->permissions()->attach($permission);
        $user = User::factory()->create(['email_verified_at' => now()]);
        $user->roles()->attach($role);

        return $user;
    }
}

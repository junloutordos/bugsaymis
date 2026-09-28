<?php

namespace Tests\Feature\Registrar;

use App\Models\FacultyLoading\SchoolYear;
use App\Models\FacultyLoading\Section;
use App\Models\Permission;
use App\Models\Registrar\StudentEnrollment;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PendingPlacementTest extends TestCase
{
    use RefreshDatabase;

    private SchoolYear $schoolYear;

    protected function setUp(): void
    {
        parent::setUp();

        $this->schoolYear = SchoolYear::create([
            'name' => '2026-2027',
            'start_date' => '2026-07-01',
            'end_date' => '2027-06-30',
            'is_current' => true,
            'status' => 'active',
        ]);
    }

    public function test_pending_placement_lists_enrolled_students_with_no_section_across_all_grades(): void
    {
        $unplacedG9 = $this->makeStudent('Cruz', 'Ben');
        $unplacedG7 = $this->makeStudent('Reyes', 'Ana');
        $placed     = $this->makeStudent('Santos', 'Cid');

        $section = Section::create([
            'levelid' => 8, 'sectionname' => 'Lithium', 'syid' => 2026,
            'school_year_id' => $this->schoolYear->id, 'capacity' => 30, 'is_active' => true,
        ]);

        StudentEnrollment::create([
            'student_id' => $unplacedG7, 'school_year_id' => $this->schoolYear->id,
            'section_id' => null, 'grade_level' => 7, 'enrollment_type' => 'new',
            'status' => 'enrolled', 'enrollment_date' => '2026-07-20',
        ]);
        StudentEnrollment::create([
            'student_id' => $unplacedG9, 'school_year_id' => $this->schoolYear->id,
            'section_id' => null, 'grade_level' => 9, 'enrollment_type' => 'new',
            'status' => 'enrolled', 'enrollment_date' => '2026-07-21',
        ]);
        StudentEnrollment::create([
            'student_id' => $placed, 'school_year_id' => $this->schoolYear->id,
            'section_id' => $section->id, 'grade_level' => 8, 'enrollment_type' => 'new',
            'status' => 'enrolled', 'enrollment_date' => '2026-07-20',
        ]);

        $response = $this->actingAs($this->userWithPermission('students.enrollment.view'))
            ->get(route('registrar.enrollment.pending-placement', ['school_year_id' => $this->schoolYear->id]));

        $response->assertInertia(fn ($page) => $page
            ->component('Registrar/Enrollment/PendingPlacement')
            ->has('students', 2)
            ->where('students.0.full_name', 'Cruz, Ben')
            ->where('students.0.grade_level', 9)
            ->where('students.1.full_name', 'Reyes, Ana')
        );
    }

    public function test_manager_can_mark_pending_students_as_withdrawn(): void
    {
        $studentId = $this->makeStudent('Reyes', 'Ana');
        $enrollment = StudentEnrollment::create([
            'student_id' => $studentId, 'school_year_id' => $this->schoolYear->id,
            'section_id' => null, 'grade_level' => 7, 'enrollment_type' => 'new',
            'status' => 'enrolled', 'enrollment_date' => '2026-07-20',
        ]);

        $this->actingAs($this->userWithPermission('students.enrollment.manage'))
            ->post(route('registrar.enrollment.mark-withdrawn'), [
                'enrollment_ids' => [$enrollment->id],
                'reason' => 'Did not report for classes',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $fresh = $enrollment->fresh();
        $this->assertSame('withdrawn', $fresh->status);
        $this->assertStringContainsString('Did not report for classes', $fresh->notes);
    }

    public function test_mark_withdrawn_skips_already_placed_students_without_failing_the_batch(): void
    {
        $section = Section::create([
            'levelid' => 7, 'sectionname' => 'Lithium', 'syid' => 2026,
            'school_year_id' => $this->schoolYear->id, 'capacity' => 30, 'is_active' => true,
        ]);
        $pendingId = $this->makeStudent('Reyes', 'Ana');
        $placedId  = $this->makeStudent('Cruz', 'Ben');

        $pending = StudentEnrollment::create([
            'student_id' => $pendingId, 'school_year_id' => $this->schoolYear->id,
            'section_id' => null, 'grade_level' => 7, 'enrollment_type' => 'new',
            'status' => 'enrolled', 'enrollment_date' => '2026-07-20',
        ]);
        $placed = StudentEnrollment::create([
            'student_id' => $placedId, 'school_year_id' => $this->schoolYear->id,
            'section_id' => $section->id, 'grade_level' => 7, 'enrollment_type' => 'new',
            'status' => 'enrolled', 'enrollment_date' => '2026-07-20',
        ]);

        $this->actingAs($this->userWithPermission('students.enrollment.manage'))
            ->post(route('registrar.enrollment.mark-withdrawn'), [
                'enrollment_ids' => [$pending->id, $placed->id],
            ])
            ->assertRedirect()
            ->assertSessionHas('success', '1 student(s) marked as withdrawn. 1 skipped (no longer pending placement).');

        $this->assertSame('withdrawn', $pending->fresh()->status);
        $this->assertSame('enrolled', $placed->fresh()->status);
    }

    public function test_view_only_user_cannot_mark_students_withdrawn(): void
    {
        $studentId = $this->makeStudent('Reyes', 'Ana');
        $enrollment = StudentEnrollment::create([
            'student_id' => $studentId, 'school_year_id' => $this->schoolYear->id,
            'section_id' => null, 'grade_level' => 7, 'enrollment_type' => 'new',
            'status' => 'enrolled', 'enrollment_date' => '2026-07-20',
        ]);

        $this->actingAs($this->userWithPermission('students.enrollment.view'))
            ->post(route('registrar.enrollment.mark-withdrawn'), [
                'enrollment_ids' => [$enrollment->id],
            ])
            ->assertForbidden();

        $this->assertSame('enrolled', $enrollment->fresh()->status);
    }

    private function makeStudent(string $lastName, string $firstName): int
    {
        return DB::table('students')->insertGetId([
            'lastname' => $lastName,
            'firstname' => $firstName,
            'middlename' => null,
            'sex' => 'Female',
            'status' => 'active',
        ]);
    }

    private function userWithPermission(string $permissionName): User
    {
        $permission = Permission::firstOrCreate(
            ['name' => $permissionName],
            ['module' => 'Registrar', 'description' => $permissionName],
        );
        $role = Role::create(['name' => 'Registrar Test '.uniqid()]);
        $role->permissions()->attach($permission);
        $user = User::factory()->create(['email_verified_at' => now()]);
        $user->roles()->attach($role);

        return $user;
    }
}

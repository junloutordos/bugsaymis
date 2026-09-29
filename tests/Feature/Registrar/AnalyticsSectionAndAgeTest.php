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

class AnalyticsSectionAndAgeTest extends TestCase
{
    use RefreshDatabase;

    public function test_section_utilisation_excludes_elective_and_science_core_sections(): void
    {
        $schoolYear = $this->makeSchoolYear();

        $this->makeSection($schoolYear, ['sectionname' => 'Aquamarine', 'section_code' => 'G7-A']);
        $this->makeSection($schoolYear, ['sectionname' => 'ELEC-EL-DS-G10']);
        $this->makeSection($schoolYear, ['sectionname' => 'SCI-BIO3L2-G11-1']);

        $response = $this->actingAs($this->userWithPermission('students.analytics.view'))
            ->get(route('registrar.analytics.index', ['school_year_id' => $schoolYear->id]));

        $response->assertInertia(fn ($page) => $page
            ->component('Registrar/Analytics/Index')
            ->has('sectionStats', 1)
            ->where('sectionStats.0.name', 'Aquamarine')
        );
    }

    public function test_average_age_excludes_placeholder_zero_date_birthdays(): void
    {
        $schoolYear = $this->makeSchoolYear();

        $real      = $this->makeStudent(['birthday' => now()->subYears(13)->toDateString()]);
        $corrupted = $this->makeStudent(['birthday' => '0000-00-00']);

        foreach ([$real, $corrupted] as $studentId) {
            StudentEnrollment::create([
                'student_id' => $studentId, 'school_year_id' => $schoolYear->id,
                'section_id' => null, 'grade_level' => 8, 'enrollment_type' => 'new',
                'status' => 'enrolled', 'enrollment_date' => '2026-07-20',
            ]);
        }

        $response = $this->actingAs($this->userWithPermission('students.analytics.view'))
            ->get(route('registrar.analytics.index', ['school_year_id' => $schoolYear->id]));

        $response->assertInertia(fn ($page) => $page
            ->component('Registrar/Analytics/Index')
            ->where('ageByGrade.8', 13)
        );
    }

    private function makeSchoolYear(): SchoolYear
    {
        return SchoolYear::create([
            'name' => '2026-2027', 'start_date' => '2026-07-01', 'end_date' => '2027-06-30',
            'is_current' => true, 'status' => 'active',
        ]);
    }

    private function makeSection(SchoolYear $schoolYear, array $overrides = []): Section
    {
        return Section::create(array_merge([
            'levelid' => 7,
            'sectionname' => 'Unnamed',
            'syid' => $schoolYear->id,
            'school_year_id' => $schoolYear->id,
            'capacity' => 35,
            'is_active' => true,
        ], $overrides));
    }

    private function makeStudent(array $overrides = []): int
    {
        return DB::table('students')->insertGetId(array_merge([
            'lastname' => 'Test', 'firstname' => 'Student', 'sex' => 'Female', 'status' => 'active',
        ], $overrides));
    }

    private function userWithPermission(string $permissionName): User
    {
        $permission = Permission::firstOrCreate(
            ['name' => $permissionName],
            ['module' => 'Registrar', 'description' => $permissionName],
        );
        $role = Role::create(['name' => 'Registrar Analytics Test '.uniqid()]);
        $role->permissions()->attach($permission);
        $user = User::factory()->create(['email_verified_at' => now()]);
        $user->roles()->attach($role);

        return $user;
    }
}

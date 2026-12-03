<?php

namespace Tests\Feature\Registrar;

use App\Models\FacultyLoading\SchoolYear;
use App\Models\Permission;
use App\Models\Registrar\StudentEnrollment;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AnalyticsDemographicsTest extends TestCase
{
    use RefreshDatabase;

    public function test_analytics_index_includes_demographics_and_geographic_data(): void
    {
        $schoolYear = SchoolYear::create([
            'name' => '2026-2027', 'start_date' => '2026-07-01', 'end_date' => '2027-06-30',
            'is_current' => true, 'status' => 'active',
        ]);

        DB::table('psgc_provinces')->insert([
            'code' => '160200000', 'name' => 'Agusan Del Norte', 'region_code' => '160000000', 'type' => 'province',
        ]);

        $male      = $this->makeStudent(['sex' => 'Male', 'birthday' => now()->subYears(13)->toDateString(), 'province' => 'Agusan Del Norte']);
        $female    = $this->makeStudent(['sex' => 'Female', 'birthday' => now()->subYears(12)->toDateString(), 'province' => 'Agusan Del Norte']);
        $withdrawn = $this->makeStudent(['sex' => 'Male']);

        StudentEnrollment::create([
            'student_id' => $male, 'school_year_id' => $schoolYear->id, 'section_id' => 1,
            'grade_level' => 7, 'enrollment_type' => 'new', 'status' => 'enrolled', 'enrollment_date' => '2026-07-20',
        ]);
        StudentEnrollment::create([
            'student_id' => $female, 'school_year_id' => $schoolYear->id, 'section_id' => 1,
            'grade_level' => 7, 'enrollment_type' => 'returning', 'status' => 'enrolled', 'enrollment_date' => '2026-07-20',
        ]);
        StudentEnrollment::create([
            'student_id' => $withdrawn, 'school_year_id' => $schoolYear->id, 'section_id' => 1,
            'grade_level' => 7, 'enrollment_type' => 'new', 'status' => 'withdrawn', 'enrollment_date' => '2026-07-20',
        ]);

        $pending = $this->makeStudent(['sex' => 'Male', 'birthday' => now()->subYears(20)->toDateString(), 'province' => 'Agusan Del Norte']);
        StudentEnrollment::create([
            'student_id' => $pending, 'school_year_id' => $schoolYear->id, 'section_id' => null,
            'grade_level' => 7, 'enrollment_type' => 'new', 'status' => 'enrolled', 'enrollment_date' => '2026-07-20',
        ]);

        $response = $this->actingAs($this->userWithPermission('students.analytics.view'))
            ->get(route('registrar.analytics.index', ['school_year_id' => $schoolYear->id]));

        $response->assertInertia(fn ($page) => $page
            ->component('Registrar/Analytics/Index')
            ->where('sexDist.Male', 1)
            ->where('sexDist.Female', 1)
            ->where('enrollmentTypeDist.new', 1)
            ->where('enrollmentTypeDist.returning', 1)
            ->where('statusMix.enrolled', 3)
            ->where('statusMix.withdrawn', 1)
            ->where('pendingPlacementCount', 1)
            ->where('ageByGrade.7', 12.5)
            ->where('geographic.provinces.0.code', '160200000')
            ->where('geographic.provinces.0.count', 2)
        );
    }

    public function test_geographic_cities_endpoint_returns_scoped_counts(): void
    {
        $schoolYear = SchoolYear::create([
            'name' => '2026-2027', 'start_date' => '2026-07-01', 'end_date' => '2027-06-30',
            'is_current' => true, 'status' => 'active',
        ]);
        DB::table('psgc_provinces')->insert([
            'code' => '160200000', 'name' => 'Agusan Del Norte', 'region_code' => '160000000', 'type' => 'province',
        ]);
        DB::table('psgc_cities')->insert([
            'code' => '160202000', 'name' => 'City of Butuan', 'province_code' => '160200000', 'region_code' => '160000000',
        ]);
        $studentId = $this->makeStudent(['province' => 'Agusan Del Norte', 'municipal' => 'City of Butuan']);
        StudentEnrollment::create([
            'student_id' => $studentId, 'school_year_id' => $schoolYear->id, 'section_id' => 1,
            'grade_level' => 7, 'enrollment_type' => 'new', 'status' => 'enrolled', 'enrollment_date' => '2026-07-20',
        ]);

        $response = $this->actingAs($this->userWithPermission('students.analytics.view'))
            ->get(route('registrar.analytics.geographic-cities', ['provinceCode' => '160200000', 'school_year_id' => $schoolYear->id]));

        $response->assertOk()->assertJson([
            'cities' => [['code' => '160202000', 'name' => 'City of Butuan', 'count' => 1]],
            'unmatched_count' => 0,
        ]);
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

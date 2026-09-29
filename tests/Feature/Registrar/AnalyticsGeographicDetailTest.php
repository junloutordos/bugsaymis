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

class AnalyticsGeographicDetailTest extends TestCase
{
    use RefreshDatabase;

    public function test_geographic_students_endpoint_returns_matched_students(): void
    {
        DB::table('psgc_provinces')->insert([
            'code' => '160200000', 'name' => 'Agusan Del Norte', 'region_code' => '160000000', 'type' => 'province',
        ]);
        DB::table('psgc_cities')->insert([
            'code' => '160202000', 'name' => 'City of Butuan', 'province_code' => '160200000', 'region_code' => '160000000',
        ]);

        $schoolYear = $this->makeSchoolYear();
        $section = Section::create([
            'levelid' => 7, 'sectionname' => 'Aquamarine', 'syid' => $schoolYear->id,
            'school_year_id' => $schoolYear->id, 'capacity' => 35, 'is_active' => true,
        ]);

        $studentId = $this->makeStudent([
            'firstname' => 'Juan', 'lastname' => 'Dela Cruz',
            'province' => 'Agusan Del Norte', 'municipal' => 'Butuan City (Capital)',
        ]);
        StudentEnrollment::create([
            'student_id' => $studentId, 'school_year_id' => $schoolYear->id,
            'section_id' => $section->id, 'grade_level' => 7, 'enrollment_type' => 'new',
            'status' => 'enrolled', 'enrollment_date' => '2026-07-20',
        ]);

        $response = $this->actingAs($this->userWithPermission('students.analytics.view'))
            ->get(route('registrar.analytics.geographic-students', [
                'provinceCode' => '160200000', 'cityCode' => '160202000', 'school_year_id' => $schoolYear->id,
            ]));

        $response->assertOk()->assertJson([
            ['name' => 'Dela Cruz, Juan', 'grade' => 7, 'section' => 'Aquamarine'],
        ]);
    }

    public function test_unidentifiable_addresses_endpoint_requires_permission(): void
    {
        $schoolYear = $this->makeSchoolYear();

        $response = $this->actingAs(User::factory()->create(['email_verified_at' => now()]))
            ->get(route('registrar.analytics.unidentifiable-addresses', ['school_year_id' => $schoolYear->id]));

        $response->assertForbidden();
    }

    public function test_unidentifiable_addresses_endpoint_returns_unresolved_students(): void
    {
        DB::table('psgc_provinces')->insert([
            'code' => '160200000', 'name' => 'Agusan Del Norte', 'region_code' => '160000000', 'type' => 'province',
        ]);
        DB::table('psgc_cities')->insert([
            'code' => '160202000', 'name' => 'City of Butuan', 'province_code' => '160200000', 'region_code' => '160000000',
        ]);

        $schoolYear = $this->makeSchoolYear();

        $good = $this->makeStudent(['firstname' => 'Good', 'lastname' => 'One', 'province' => 'Agusan Del Norte', 'municipal' => 'Butuan City']);
        $bad  = $this->makeStudent(['firstname' => 'Bert', 'lastname' => 'Balaba', 'province' => 'Agusn Del Norte', 'municipal' => 'Butuan City']);

        foreach ([$good, $bad] as $studentId) {
            StudentEnrollment::create([
                'student_id' => $studentId, 'school_year_id' => $schoolYear->id,
                'section_id' => null, 'grade_level' => 7, 'enrollment_type' => 'new',
                'status' => 'enrolled', 'enrollment_date' => '2026-07-20',
            ]);
        }

        $response = $this->actingAs($this->userWithPermission('students.analytics.view'))
            ->get(route('registrar.analytics.unidentifiable-addresses', ['school_year_id' => $schoolYear->id]));

        $response->assertOk()->assertJson([
            ['name' => 'Balaba, Bert', 'province_text' => 'Agusn Del Norte'],
        ]);
        $response->assertJsonCount(1);
    }

    public function test_caraga_breakdown_endpoint_returns_grouped_cities(): void
    {
        DB::table('psgc_provinces')->insert([
            'code' => '160200000', 'name' => 'Agusan Del Norte', 'region_code' => '160000000', 'type' => 'province',
        ]);
        DB::table('psgc_cities')->insert([
            'code' => '160202000', 'name' => 'City of Butuan', 'province_code' => '160200000', 'region_code' => '160000000',
        ]);

        $schoolYear = $this->makeSchoolYear();
        $studentId = $this->makeStudent(['province' => 'Agusan Del Norte', 'municipal' => 'Butuan City']);
        StudentEnrollment::create([
            'student_id' => $studentId, 'school_year_id' => $schoolYear->id,
            'section_id' => null, 'grade_level' => 7, 'enrollment_type' => 'new',
            'status' => 'enrolled', 'enrollment_date' => '2026-07-20',
        ]);

        $response = $this->actingAs($this->userWithPermission('students.analytics.view'))
            ->get(route('registrar.analytics.caraga-breakdown', ['school_year_id' => $schoolYear->id]));

        $response->assertOk()->assertJson([
            'caraga' => [
                ['name' => 'Agusan Del Norte', 'total' => 1, 'cities' => [
                    ['code' => '160202000', 'name' => 'City of Butuan', 'count' => 1],
                ]],
            ],
            'other' => [],
        ]);
    }

    public function test_print_geographic_breakdown_renders_inertia_page_with_breakdown_and_permission_gate(): void
    {
        DB::table('psgc_provinces')->insert([
            'code' => '160200000', 'name' => 'Agusan Del Norte', 'region_code' => '160000000', 'type' => 'province',
        ]);
        DB::table('psgc_cities')->insert([
            'code' => '160202000', 'name' => 'City of Butuan', 'province_code' => '160200000', 'region_code' => '160000000',
        ]);

        $schoolYear = $this->makeSchoolYear();
        $studentId = $this->makeStudent(['province' => 'Agusan Del Norte', 'municipal' => 'Butuan City']);
        StudentEnrollment::create([
            'student_id' => $studentId, 'school_year_id' => $schoolYear->id,
            'section_id' => null, 'grade_level' => 7, 'enrollment_type' => 'new',
            'status' => 'enrolled', 'enrollment_date' => '2026-07-20',
        ]);

        $response = $this->actingAs($this->userWithPermission('students.analytics.view'))
            ->get(route('registrar.analytics.geographic-print', ['school_year_id' => $schoolYear->id]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Registrar/Analytics/PrintGeographicBreakdown')
            ->where('schoolYearName', '2026-2027')
            ->where('breakdown.caraga.0.name', 'Agusan Del Norte')
            ->where('breakdown.caraga.0.cities.0.name', 'City of Butuan')
        );

        $forbidden = $this->actingAs(User::factory()->create(['email_verified_at' => now()]))
            ->get(route('registrar.analytics.geographic-print', ['school_year_id' => $schoolYear->id]));
        $forbidden->assertForbidden();
    }

    private function makeSchoolYear(): SchoolYear
    {
        return SchoolYear::create([
            'name' => '2026-2027', 'start_date' => '2026-07-01', 'end_date' => '2027-06-30',
            'is_current' => true, 'status' => 'active',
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

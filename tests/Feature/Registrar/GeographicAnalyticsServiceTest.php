<?php

namespace Tests\Feature\Registrar;

use App\Models\FacultyLoading\SchoolYear;
use App\Models\Registrar\StudentEnrollment;
use App\Services\Registrar\GeographicAnalyticsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class GeographicAnalyticsServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_province_counts_matches_by_name_and_buckets_unmatched(): void
    {
        DB::table('psgc_provinces')->insert([
            ['code' => '160200000', 'name' => 'Agusan Del Norte', 'region_code' => '160000000', 'type' => 'province'],
            ['code' => '160300000', 'name' => 'Agusan Del Sur', 'region_code' => '160000000', 'type' => 'province'],
        ]);

        $schoolYear = SchoolYear::create([
            'name' => '2026-2027', 'start_date' => '2026-07-01', 'end_date' => '2027-06-30',
            'is_current' => true, 'status' => 'active',
        ]);

        $matchedA  = $this->makeStudent(['province' => ' agusan del norte ']); // whitespace + case variance
        $matchedB  = $this->makeStudent(['province' => 'Agusan Del Norte']);
        $unmatched = $this->makeStudent(['province' => 'Atlantis']);

        foreach ([$matchedA, $matchedB, $unmatched] as $studentId) {
            StudentEnrollment::create([
                'student_id' => $studentId, 'school_year_id' => $schoolYear->id,
                'section_id' => null, 'grade_level' => 7, 'enrollment_type' => 'new',
                'status' => 'enrolled', 'enrollment_date' => '2026-07-20',
            ]);
        }

        $result = (new GeographicAnalyticsService())->provinceCounts($schoolYear->id);

        $this->assertSame([['code' => '160200000', 'name' => 'Agusan Del Norte', 'count' => 2]], $result['provinces']);
        $this->assertSame(1, $result['unmatched_count']);
    }

    public function test_city_counts_scoped_to_a_single_province(): void
    {
        DB::table('psgc_provinces')->insert([
            'code' => '160200000', 'name' => 'Agusan Del Norte', 'region_code' => '160000000', 'type' => 'province',
        ]);
        DB::table('psgc_cities')->insert([
            'code' => '160202000', 'name' => 'City of Butuan', 'province_code' => '160200000', 'region_code' => '160000000',
        ]);

        $schoolYear = SchoolYear::create([
            'name' => '2026-2027', 'start_date' => '2026-07-01', 'end_date' => '2027-06-30',
            'is_current' => true, 'status' => 'active',
        ]);

        $studentId = $this->makeStudent(['province' => 'Agusan Del Norte', 'municipal' => 'City of Butuan']);
        StudentEnrollment::create([
            'student_id' => $studentId, 'school_year_id' => $schoolYear->id,
            'section_id' => null, 'grade_level' => 7, 'enrollment_type' => 'new',
            'status' => 'enrolled', 'enrollment_date' => '2026-07-20',
        ]);

        $result = (new GeographicAnalyticsService())->cityCounts($schoolYear->id, '160200000');

        $this->assertSame([['code' => '160202000', 'name' => 'City of Butuan', 'count' => 1]], $result['cities']);
        $this->assertSame(0, $result['unmatched_count']);
    }

    private function makeStudent(array $overrides = []): int
    {
        return DB::table('students')->insertGetId(array_merge([
            'lastname' => 'Test', 'firstname' => 'Student', 'sex' => 'Female', 'status' => 'active',
        ], $overrides));
    }
}

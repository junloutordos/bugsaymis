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
                'section_id' => 1, 'grade_level' => 7, 'enrollment_type' => 'new',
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
            'section_id' => 1, 'grade_level' => 7, 'enrollment_type' => 'new',
            'status' => 'enrolled', 'enrollment_date' => '2026-07-20',
        ]);

        $result = (new GeographicAnalyticsService())->cityCounts($schoolYear->id, '160200000');

        $this->assertSame([['code' => '160202000', 'name' => 'City of Butuan', 'count' => 1]], $result['cities']);
        $this->assertSame(0, $result['unmatched_count']);
    }

    public function test_city_counts_matches_legacy_name_format_variants(): void
    {
        // psgc_cities stores the PSGC-official "City of X" form; legacy/imported
        // student records use "X City", "X CITY (CAPITAL)", or even bare "X" —
        // all of these must resolve to the same city (real prod pattern: 524 of
        // 681 enrolled students failed to match before this normalization).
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

        $variants = [
            'Butuan City',
            "BUTUAN CITY (CAPITAL)",
            "\tButuan City", // stray leading tab seen in real data
            'Butuan',        // bare, no "City" qualifier at all
        ];
        foreach ($variants as $municipal) {
            $studentId = $this->makeStudent(['province' => 'Agusan Del Norte', 'municipal' => $municipal]);
            StudentEnrollment::create([
                'student_id' => $studentId, 'school_year_id' => $schoolYear->id,
                'section_id' => 1, 'grade_level' => 7, 'enrollment_type' => 'new',
                'status' => 'enrolled', 'enrollment_date' => '2026-07-20',
            ]);
        }

        $result = (new GeographicAnalyticsService())->cityCounts($schoolYear->id, '160200000');

        $this->assertSame([['code' => '160202000', 'name' => 'City of Butuan', 'count' => 4]], $result['cities']);
        $this->assertSame(0, $result['unmatched_count']);
    }

    public function test_students_in_city_returns_name_grade_and_section(): void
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

        $section = \App\Models\FacultyLoading\Section::create([
            'levelid' => 7, 'sectionname' => 'Aquamarine', 'syid' => $schoolYear->id,
            'school_year_id' => $schoolYear->id, 'capacity' => 35, 'is_active' => true,
        ]);

        $studentId = $this->makeStudent([
            'firstname' => 'Juan', 'lastname' => 'Dela Cruz',
            'houseno' => '885A Lauraville Subd.', 'barangay' => 'Limaha',
            'province' => 'Agusan Del Norte', 'municipal' => 'Butuan City (Capital)',
        ]);
        StudentEnrollment::create([
            'student_id' => $studentId, 'school_year_id' => $schoolYear->id,
            'section_id' => $section->id, 'grade_level' => 7, 'enrollment_type' => 'new',
            'status' => 'enrolled', 'enrollment_date' => '2026-07-20',
        ]);

        $result = (new GeographicAnalyticsService())->studentsInCity($schoolYear->id, '160200000', '160202000');

        $this->assertSame([[
            'name' => 'Dela Cruz, Juan', 'grade' => 7, 'section' => 'Aquamarine',
            'address' => '885A Lauraville Subd., Brgy. Limaha, Butuan City (Capital), Agusan Del Norte',
        ]], $result);
    }

    public function test_unidentifiable_addresses_covers_province_and_city_level_failures(): void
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

        $goodProvinceAndCity = $this->makeStudent(['firstname' => 'Good', 'lastname' => 'One', 'province' => 'Agusan Del Norte', 'municipal' => 'Butuan City']);
        $badProvince         = $this->makeStudent([
            'firstname' => 'Bert', 'lastname' => 'Balaba', 'houseno' => '12 Rizal St.', 'barangay' => 'Poblacion',
            'province' => 'Agusn Del Norte', 'municipal' => 'Butuan City',
        ]);
        $badCity             = $this->makeStudent(['firstname' => 'Zab', 'lastname' => 'Cahilog', 'province' => 'Agusan Del Norte', 'municipal' => 'Bituan']);

        foreach ([$goodProvinceAndCity, $badProvince, $badCity] as $studentId) {
            StudentEnrollment::create([
                'student_id' => $studentId, 'school_year_id' => $schoolYear->id,
                'section_id' => 1, 'grade_level' => 7, 'enrollment_type' => 'new',
                'status' => 'enrolled', 'enrollment_date' => '2026-07-20',
            ]);
        }

        $result = (new GeographicAnalyticsService())->unidentifiableAddresses($schoolYear->id);

        $byName = collect($result)->keyBy('name');
        $this->assertSame(['Balaba, Bert', 'Cahilog, Zab'], $byName->keys()->sort()->values()->all());
        $this->assertSame('12 Rizal St., Brgy. Poblacion, Butuan City, Agusn Del Norte', $byName['Balaba, Bert']['address']);
    }

    public function test_caraga_breakdown_groups_cities_by_province_and_lists_other_provinces_separately(): void
    {
        DB::table('psgc_provinces')->insert([
            ['code' => '160200000', 'name' => 'Agusan Del Norte', 'region_code' => '160000000', 'type' => 'province'],
            ['code' => '166700000', 'name' => 'Surigao Del Norte', 'region_code' => '160000000', 'type' => 'province'],
            // Outside Caraga — must land in "other", not "caraga".
            ['code' => '063000000', 'name' => 'Iloilo', 'region_code' => '060000000', 'type' => 'province'],
            // Outside Caraga with zero matched students — must not appear at all.
            ['code' => '045500000', 'name' => 'Quezon', 'region_code' => '040000000', 'type' => 'province'],
        ]);
        DB::table('psgc_cities')->insert([
            ['code' => '160202000', 'name' => 'City of Butuan', 'province_code' => '160200000', 'region_code' => '160000000'],
            // No student matches this one — must still appear, at count 0.
            ['code' => '160201000', 'name' => 'Buenavista', 'province_code' => '160200000', 'region_code' => '160000000'],
            ['code' => '166724000', 'name' => 'City of Surigao', 'province_code' => '166700000', 'region_code' => '160000000'],
            ['code' => '063022000', 'name' => 'City of Iloilo', 'province_code' => '063000000', 'region_code' => '060000000'],
            // No student matches this one either — in "other", zero-count cities are omitted.
            ['code' => '063001000', 'name' => 'Ajuy', 'province_code' => '063000000', 'region_code' => '060000000'],
        ]);

        $schoolYear = SchoolYear::create([
            'name' => '2026-2027', 'start_date' => '2026-07-01', 'end_date' => '2027-06-30',
            'is_current' => true, 'status' => 'active',
        ]);

        $butuanStudents = [
            $this->makeStudent(['province' => 'Agusan Del Norte', 'municipal' => 'Butuan City']),
            $this->makeStudent(['province' => 'Agusan Del Norte', 'municipal' => 'Butuan City']),
        ];
        $surigaoStudent = $this->makeStudent(['province' => 'Surigao Del Norte', 'municipal' => 'Surigao City']);
        $iloiloStudent  = $this->makeStudent(['province' => 'Iloilo', 'municipal' => 'City of Iloilo']);

        foreach ([...$butuanStudents, $surigaoStudent, $iloiloStudent] as $studentId) {
            StudentEnrollment::create([
                'student_id' => $studentId, 'school_year_id' => $schoolYear->id,
                'section_id' => 1, 'grade_level' => 7, 'enrollment_type' => 'new',
                'status' => 'enrolled', 'enrollment_date' => '2026-07-20',
            ]);
        }

        $result = (new GeographicAnalyticsService())->caragaBreakdown($schoolYear->id);

        $byProvince = collect($result['caraga'])->keyBy('name');
        $this->assertSame(['Agusan Del Norte', 'Surigao Del Norte'], $byProvince->keys()->all());

        $agusan = $byProvince['Agusan Del Norte'];
        $this->assertSame(2, $agusan['total']);
        $this->assertSame([
            ['code' => '160202000', 'name' => 'City of Butuan', 'count' => 2],
            ['code' => '160201000', 'name' => 'Buenavista', 'count' => 0],
        ], $agusan['cities']);

        $surigao = $byProvince['Surigao Del Norte'];
        $this->assertSame(1, $surigao['total']);
        $this->assertSame([['code' => '166724000', 'name' => 'City of Surigao', 'count' => 1]], $surigao['cities']);

        // "other" only includes provinces outside Caraga with at least one
        // matched student (Quezon has none, so it never appears), and only
        // their non-zero cities (Ajuy stays hidden, unlike Caraga's Buenavista).
        $other = collect($result['other'])->keyBy('name');
        $this->assertSame(['Iloilo'], $other->keys()->all());
        $this->assertSame(1, $other['Iloilo']['total']);
        $this->assertSame([['code' => '063022000', 'name' => 'City of Iloilo', 'count' => 1]], $other['Iloilo']['cities']);
    }

    public function test_every_geographic_figure_excludes_students_pending_section_placement(): void
    {
        [$schoolYear] = $this->seedButuan();
        $this->enrol($schoolYear, ['province' => 'Agusan Del Norte', 'municipal' => 'Butuan City'], 1);
        $this->enrol($schoolYear, ['province' => 'Agusan Del Norte', 'municipal' => 'Butuan City'], null);
        $this->enrol($schoolYear, ['province' => 'Atlantis'], null);

        $service = new GeographicAnalyticsService();

        $this->assertSame(1, (int) $service->provinceCounts($schoolYear->id)['provinces'][0]['count']);
        $this->assertSame(0, (int) $service->provinceCounts($schoolYear->id)['unmatched_count']);
        $this->assertSame(1, $service->cityCounts($schoolYear->id, '160200000')['cities'][0]['count']);
        $this->assertSame(1, (int) $service->caragaBreakdown($schoolYear->id)['caraga'][0]['total']);
        $this->assertCount(1, $service->studentsInCity($schoolYear->id, '160200000', '160202000'));
        $this->assertSame([], $service->unidentifiableAddresses($schoolYear->id));
    }

    public function test_totals_account_for_unidentified_city_and_blank_province(): void
    {
        [$schoolYear] = $this->seedButuan();
        $this->enrol($schoolYear, ['province' => 'Agusan Del Norte', 'municipal' => 'Butuan City'], 1);
        $this->enrol($schoolYear, ['province' => 'Agusan Del Norte', 'municipal' => 'Nowhere'], 1);
        $this->enrol($schoolYear, ['province' => null], 1);
        $this->enrol($schoolYear, ['province' => ''], 1);

        $service = new GeographicAnalyticsService();

        $province = $service->caragaBreakdown($schoolYear->id)['caraga'][0];
        $this->assertSame(2, (int) $province['total']);
        $this->assertSame(1, $province['unidentified_count']);
        $this->assertSame(2, (int) $service->provinceCounts($schoolYear->id)['unmatched_count']);
    }

    private function seedButuan(): array
    {
        DB::table('psgc_provinces')->insert([
            'code' => '160200000', 'name' => 'Agusan Del Norte', 'region_code' => '160000000', 'type' => 'province',
        ]);
        DB::table('psgc_cities')->insert([
            'code' => '160202000', 'name' => 'City of Butuan', 'province_code' => '160200000', 'region_code' => '160000000',
        ]);

        return [SchoolYear::create([
            'name' => '2026-2027', 'start_date' => '2026-07-01', 'end_date' => '2027-06-30',
            'is_current' => true, 'status' => 'active',
        ])];
    }

    private function enrol(SchoolYear $schoolYear, array $student, ?int $sectionId): void
    {
        StudentEnrollment::create([
            'student_id' => $this->makeStudent($student), 'school_year_id' => $schoolYear->id,
            'section_id' => $sectionId, 'grade_level' => 7, 'enrollment_type' => 'new',
            'status' => 'enrolled', 'enrollment_date' => '2026-07-20',
        ]);
    }

    private function makeStudent(array $overrides = []): int
    {
        return DB::table('students')->insertGetId(array_merge([
            'lastname' => 'Test', 'firstname' => 'Student', 'sex' => 'Female', 'status' => 'active',
        ], $overrides));
    }
}

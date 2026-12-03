<?php

namespace App\Services\Registrar;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class GeographicAnalyticsService
{
    /**
     * "Actively enrolled": enrolled AND placed in a section, the same rule as
     * the analytics KPI card and the Students list. Pending Placement students
     * are left out of every geographic figure.
     */
    private function activeEnrollments(int $schoolYearId): Builder
    {
        return DB::table('student_enrollments as se')
            ->join('students as s', 's.id', '=', 'se.student_id')
            ->where('se.school_year_id', $schoolYearId)
            ->where('se.status', 'enrolled')
            ->whereNotNull('se.section_id');
    }

    /**
     * Student counts by province of origin for the given school year, matched
     * against psgc_provinces by name (student addresses are free text entered
     * via the AddressPicker, which sources its dropdown options from this same
     * table, so a case/whitespace-insensitive exact match covers the vast
     * majority of records). Anything that doesn't match a known province name
     * is counted separately rather than silently dropped.
     */
    public function provinceCounts(int $schoolYearId): array
    {
        $raw = $this->activeEnrollments($schoolYearId)
            ->selectRaw('s.province, COUNT(*) as count')
            ->groupBy('s.province')
            ->get();

        $provinces = DB::table('psgc_provinces')
            ->get(['code', 'name'])
            ->keyBy(fn ($p) => $this->coreKey($p->name));

        $byCode = [];
        $unmatchedCount = 0;

        foreach ($raw as $row) {
            $province = $provinces->get($this->coreKey($row->province));
            if ($province) {
                $byCode[$province->code] ??= ['code' => $province->code, 'name' => $province->name, 'count' => 0];
                $byCode[$province->code]['count'] += $row->count;
            } else {
                $unmatchedCount += $row->count;
            }
        }

        return ['provinces' => array_values($byCode), 'unmatched_count' => $unmatchedCount];
    }

    /**
     * Student counts by city/municipality of origin within a single province,
     * for the drill-down view. Same core-key matching approach as
     * provinceCounts() — see coreKey() for why exact-match isn't enough here.
     */
    public function cityCounts(int $schoolYearId, string $provinceCode): array
    {
        $provinceName = DB::table('psgc_provinces')->where('code', $provinceCode)->value('name');
        if (! $provinceName) {
            return ['cities' => [], 'unmatched_count' => 0];
        }
        $provinceKey = $this->coreKey($provinceName);

        $rows = $this->activeEnrollments($schoolYearId)
            ->whereNotNull('s.province')
            ->where('s.province', '<>', '')
            ->select('s.province', 's.municipal')
            ->get()
            ->filter(fn ($r) => $this->coreKey($r->province) === $provinceKey);

        $cities = DB::table('psgc_cities')
            ->where('province_code', $provinceCode)
            ->get(['code', 'name'])
            ->keyBy(fn ($c) => $this->coreKey($c->name));

        $byCode = [];
        $unmatchedCount = 0;

        foreach ($rows as $row) {
            $muniKey = $this->coreKey($row->municipal ?? '');
            $city = $muniKey !== '' ? $cities->get($muniKey) : null;
            if ($city) {
                $byCode[$city->code] ??= ['code' => $city->code, 'name' => $city->name, 'count' => 0];
                $byCode[$city->code]['count']++;
            } else {
                $unmatchedCount++;
            }
        }

        return ['cities' => array_values($byCode), 'unmatched_count' => $unmatchedCount];
    }

    /** PSGC region code for Caraga — PSHS-CRC's home region. */
    private const CARAGA_REGION_CODE = '160000000';

    /**
     * The map's "at a glance" overlay: every city/municipality in the Caraga
     * region (PSHS-CRC's home region — including zero-count municipalities,
     * so a gap in local recruitment is visible rather than just missing)
     * grouped by province, plus a second list of every OTHER province with
     * at least one matched student, so the panel isn't blind to scholars
     * from outside Caraga. "Other" provinces only list their non-zero
     * cities — listing every zero-count municipality nationwide would be
     * ~1,600 rows of noise with no local-recruitment purpose to serve.
     */
    public function caragaBreakdown(int $schoolYearId): array
    {
        $caragaProvinces = DB::table('psgc_provinces')
            ->where('region_code', self::CARAGA_REGION_CODE)
            ->get(['code', 'name']);

        $caraga = $caragaProvinces
            ->map(fn ($province) => $this->fullProvinceBreakdown($schoolYearId, $province->code, $province->name))
            ->values()
            ->all();

        $caragaCodes = $caragaProvinces->pluck('code')->all();
        $other = collect($this->provinceCounts($schoolYearId)['provinces'])
            ->reject(fn ($p) => in_array($p['code'], $caragaCodes, true))
            ->map(function ($p) use ($schoolYearId) {
                $counts = $this->cityCounts($schoolYearId, $p['code']);
                $cities = collect($counts['cities'])->sortByDesc('count')->values();

                return [
                    'code'               => $p['code'],
                    'name'               => $p['name'],
                    'cities'             => $cities->all(),
                    'unidentified_count' => $counts['unmatched_count'],
                    'total'              => (int) $p['count'],
                ];
            })
            ->sortByDesc('total')
            ->values()
            ->all();

        return ['caraga' => $caraga, 'other' => $other];
    }

    /** Every city in a province with its count, including zero-count cities — see caragaBreakdown(). */
    private function fullProvinceBreakdown(int $schoolYearId, string $provinceCode, string $provinceName): array
    {
        $counts  = $this->cityCounts($schoolYearId, $provinceCode);
        $matched = collect($counts['cities'])->keyBy('code');

        $cities = DB::table('psgc_cities')
            ->where('province_code', $provinceCode)
            ->get(['code', 'name'])
            ->map(fn ($c) => [
                'code'  => $c->code,
                'name'  => $c->name,
                'count' => $matched->get($c->code)['count'] ?? 0,
            ])
            ->sortByDesc('count')
            ->values();

        return [
            'code'   => $provinceCode,
            'name'   => $provinceName,
            'cities' => $cities->all(),
            'unidentified_count' => $counts['unmatched_count'],
            'total'  => $cities->sum('count') + $counts['unmatched_count'],
        ];
    }

    /**
     * Name/grade/section of every enrolled student matched to a given
     * city/municipality, for the map's hover-preview and click-through modal.
     */
    public function studentsInCity(int $schoolYearId, string $provinceCode, string $cityCode): array
    {
        $provinceName = DB::table('psgc_provinces')->where('code', $provinceCode)->value('name');
        $cityName     = DB::table('psgc_cities')->where('code', $cityCode)->value('name');
        if (! $provinceName || ! $cityName) {
            return [];
        }
        $provinceKey = $this->coreKey($provinceName);
        $cityKey     = $this->coreKey($cityName);

        return $this->activeEnrollments($schoolYearId)
            ->leftJoin('sections as sec', 'sec.id', '=', 'se.section_id')
            ->whereNotNull('s.province')
            ->where('s.province', '<>', '')
            ->select('s.firstname', 's.lastname', 's.middlename', 's.houseno', 's.barangay', 's.municipal', 's.province', 'se.grade_level', 'sec.sectionname')
            ->get()
            ->filter(fn ($r) => $this->coreKey($r->province) === $provinceKey
                && $this->coreKey($r->municipal ?? '') === $cityKey)
            ->map(fn ($r) => [
                'name'    => $this->fullName($r->lastname, $r->firstname, $r->middlename),
                'grade'   => $r->grade_level,
                'section' => $r->sectionname,
                'address' => $this->formatAddress($r),
            ])
            ->sortBy('name')
            ->values()
            ->all();
    }

    /**
     * Every enrolled student whose address doesn't fully resolve to a known
     * city — either the province text itself didn't match anything, or the
     * province matched but the municipality text didn't match a city within
     * it. Surfaced so staff can go fix the underlying student records rather
     * than the map silently dropping them into an opaque "unmatched" count.
     */
    public function unidentifiableAddresses(int $schoolYearId): array
    {
        $provincesByKey = DB::table('psgc_provinces')
            ->get(['code', 'name'])
            ->keyBy(fn ($p) => $this->coreKey($p->name));

        $cityKeysByProvinceCode = [];
        foreach (DB::table('psgc_cities')->get(['name', 'province_code']) as $city) {
            $cityKeysByProvinceCode[$city->province_code][$this->coreKey($city->name)] = true;
        }

        $rows = $this->activeEnrollments($schoolYearId)
            ->leftJoin('sections as sec', 'sec.id', '=', 'se.section_id')
            ->select('s.firstname', 's.lastname', 's.middlename', 's.houseno', 's.barangay', 's.municipal', 's.province', 'se.grade_level', 'sec.sectionname')
            ->get();

        $result = [];

        foreach ($rows as $row) {
            $provinceRaw = trim((string) $row->province);
            $province    = $provinceRaw !== '' ? $provincesByKey->get($this->coreKey($provinceRaw)) : null;

            $resolved = false;
            if ($province) {
                $cityKey  = $this->coreKey($row->municipal ?? '');
                $resolved = $cityKey !== '' && isset($cityKeysByProvinceCode[$province->code][$cityKey]);
            }

            if (! $resolved) {
                $result[] = [
                    'name'           => $this->fullName($row->lastname, $row->firstname, $row->middlename),
                    'grade'          => $row->grade_level,
                    'section'        => $row->sectionname,
                    'address'        => $this->formatAddress($row),
                    'province_text'  => $row->province,
                    'municipal_text' => $row->municipal,
                ];
            }
        }

        usort($result, fn ($a, $b) => $a['name'] <=> $b['name']);

        return $result;
    }

    private function fullName(string $lastname, string $firstname, ?string $middlename): string
    {
        $middle = $middlename ? " {$middlename}" : '';

        return trim("{$lastname}, {$firstname}{$middle}");
    }

    /** Same house-no/barangay/municipality/province builder as StudentController::idCard(). */
    private function formatAddress(object $row): string
    {
        return implode(', ', array_filter([
            $row->houseno ?? null,
            filled($row->barangay ?? '') ? 'Brgy. '.$row->barangay : null,
            $row->municipal ?? null,
            $row->province ?? null,
        ], fn ($v) => filled($v)));
    }

    /**
     * Reduces a free-text place name to a comparable core key, so both sides
     * of the match agree regardless of formatting noise. Handles the two
     * real-data gaps found in this dataset:
     *   - PSGC stores cities as "City of X" while legacy/imported student
     *     records use "X City", "X CITY (CAPITAL)", or bare "X".
     *   - Congressional-district / capital qualifiers in parentheses
     *     ("(Capital)", "(1st)", "(Municipality)") and stray whitespace
     *     (including tab characters, which SQL's TRIM() does not strip).
     */
    private function coreKey(?string $raw): string
    {
        $s = preg_replace('/\([^)]*\)/', '', (string) $raw);
        $s = preg_replace('/\s+/', ' ', $s);
        $s = strtoupper(trim($s));

        if (str_starts_with($s, 'CITY OF ')) {
            $s = substr($s, 8);
        } elseif (str_ends_with($s, ' CITY')) {
            $s = substr($s, 0, -5);
        }

        return trim($s);
    }
}

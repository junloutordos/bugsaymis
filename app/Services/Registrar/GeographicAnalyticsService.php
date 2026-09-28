<?php

namespace App\Services\Registrar;

use Illuminate\Support\Facades\DB;

class GeographicAnalyticsService
{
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
        $raw = DB::table('student_enrollments as se')
            ->join('students as s', 's.id', '=', 'se.student_id')
            ->where('se.school_year_id', $schoolYearId)
            ->where('se.status', 'enrolled')
            ->whereNotNull('s.province')
            ->where('s.province', '<>', '')
            ->selectRaw('UPPER(TRIM(s.province)) as province_key, COUNT(*) as count')
            ->groupBy('province_key')
            ->pluck('count', 'province_key');

        $provinces = DB::table('psgc_provinces')
            ->selectRaw('code, name, UPPER(TRIM(name)) as name_key')
            ->get()
            ->keyBy('name_key');

        $matched = [];
        $unmatchedCount = 0;

        foreach ($raw as $key => $count) {
            $province = $provinces->get($key);
            if ($province) {
                $matched[] = ['code' => $province->code, 'name' => $province->name, 'count' => $count];
            } else {
                $unmatchedCount += $count;
            }
        }

        return ['provinces' => $matched, 'unmatched_count' => $unmatchedCount];
    }

    /**
     * Student counts by city/municipality of origin within a single province,
     * for the drill-down view. Same name-matching approach as provinceCounts().
     */
    public function cityCounts(int $schoolYearId, string $provinceCode): array
    {
        $raw = DB::table('student_enrollments as se')
            ->join('students as s', 's.id', '=', 'se.student_id')
            ->where('se.school_year_id', $schoolYearId)
            ->where('se.status', 'enrolled')
            ->whereRaw('UPPER(TRIM(s.province)) = (SELECT UPPER(TRIM(name)) FROM psgc_provinces WHERE code = ?)', [$provinceCode])
            ->whereNotNull('s.municipal')
            ->where('s.municipal', '<>', '')
            ->selectRaw('UPPER(TRIM(s.municipal)) as city_key, COUNT(*) as count')
            ->groupBy('city_key')
            ->pluck('count', 'city_key');

        $cities = DB::table('psgc_cities')
            ->where('province_code', $provinceCode)
            ->selectRaw('code, name, UPPER(TRIM(name)) as name_key')
            ->get()
            ->keyBy('name_key');

        $matched = [];
        $unmatchedCount = 0;

        foreach ($raw as $key => $count) {
            $city = $cities->get($key);
            if ($city) {
                $matched[] = ['code' => $city->code, 'name' => $city->name, 'count' => $count];
            } else {
                $unmatchedCount += $count;
            }
        }

        return ['cities' => $matched, 'unmatched_count' => $unmatchedCount];
    }
}

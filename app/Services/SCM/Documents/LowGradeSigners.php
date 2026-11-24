<?php

namespace App\Services\SCM\Documents;

use App\Services\SCM\ScmDataCollector;
use Illuminate\Support\Facades\DB;

/**
 * Who signs the Report on Low Grade besides the adviser and the subject teachers: the grade level's Life Coach (one for
 * the whole report) and the Dorm Manager of each dormer student's sex (none for a non-dormer). Snapshots frozen before
 * entries carried `sex`/`dormer` are filled in from the student record.
 */
final class LowGradeSigners
{
    public const LIFE_COACH = 'life_coach';

    public const DORM_MALE = 'dorm_manager_male';

    public const DORM_FEMALE = 'dorm_manager_female';

    public const ROLES = [self::LIFE_COACH, self::DORM_MALE, self::DORM_FEMALE];

    /** The report's entries with `sex` and `dormer` present on every one. @return list<array> */
    public static function entries(array $vm): array
    {
        $entries = $vm['documents']['low_grade_report']['entries'] ?? [];
        $missing = array_values(array_unique(array_map(
            fn ($e) => (int) $e['student_id'],
            array_filter($entries, fn ($e) => ! array_key_exists('sex', $e) || ! array_key_exists('dormer', $e)),
        )));
        $students = $missing === [] ? collect() : DB::table('students')->whereIn('id', $missing)->get(['id', 'sex', 'dormer', 'dormer1'])->keyBy('id');

        return array_map(function ($e) use ($students) {
            if (array_key_exists('sex', $e) && array_key_exists('dormer', $e)) {
                return $e;
            }
            $st = $students->get((int) $e['student_id']);

            return $e + [
                'sex' => strtoupper(substr((string) ($st->sex ?? ''), 0, 1)) === 'M' ? 'M' : 'F',
                'dormer' => $st ? ScmDataCollector::isDormer($st->dormer, $st->dormer1 ?? null) : false,
            ];
        }, array_values($entries));
    }

    /** The Dorm Manager role for one entry, or null for a non-dormer (nobody signs for them). */
    public static function dormRole(array $entry): ?string
    {
        if (empty($entry['dormer'])) {
            return null;
        }

        return ($entry['sex'] ?? 'F') === 'M' ? self::DORM_MALE : self::DORM_FEMALE;
    }

    /** The extra roles this report needs signed: Life Coach if it has any entry, each Dorm Manager with a dormer entry of their sex. @return list<string> */
    public static function needed(array $vm): array
    {
        $entries = self::entries($vm);
        if ($entries === []) {
            return [];
        }
        $roles = [self::LIFE_COACH];
        foreach ($entries as $e) {
            $r = self::dormRole($e);
            $r && ! in_array($r, $roles, true) && $roles[] = $r;
        }

        return $roles;
    }
}

<?php

namespace App\Services\ClassRecord;

use Illuminate\Support\Facades\DB;

/**
 * Subjects held out of "same assessment, same day, every section": Grade 11 and 12 STEM Research
 * (STEMR2-G11, STEMR3-G12), where each section's implementation differs even under the same teacher.
 */
class SiblingPlotExemption
{
    public static function code(?string $code): bool
    {
        return $code !== null && preg_match('/^STEMR\d*-G1[12]$/i', trim($code)) === 1;
    }

    public static function subjectId(?int $subjectId): bool
    {
        if (! $subjectId) {
            return false;
        }

        return self::code(DB::table('subjects')->where('id', $subjectId)->value('code'));
    }

    /** @return array<int, int> subject ids that are exempt */
    public static function subjectIds(): array
    {
        return DB::table('subjects')->where('code', 'like', 'STEMR%-G1%')->get(['id', 'code'])
            ->filter(fn ($s) => self::code($s->code))->pluck('id')->map(fn ($id) => (int) $id)->all();
    }
}

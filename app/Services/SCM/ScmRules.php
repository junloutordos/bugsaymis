<?php

namespace App\Services\SCM;

use App\Models\SCM\ScmStandingRule;

class ScmRules
{
    public const DEFAULTS = [
        'directors_list_gwa' => 1.50,
        'standard_gwa' => 2.25,
        'max_unexcused' => 7.0,
        'low_grade_threshold' => 2.75,
        'probation_at' => 8.0,
        'termination_at' => 13.0,
        'character_min_raters' => 5.0,   // CIM 4.6 §3.4.2.2 — mode of at least five faculty
    ];

    /** @param array<string,float> $values */
    public function __construct(private array $values = [])
    {
        $this->values = array_merge(self::DEFAULTS, $values);
    }

    public function get(string $key): float
    {
        return (float) $this->values[$key];
    }

    public function all(): array
    {
        return $this->values;
    }

    public static function forSchoolYear(int $schoolYearId): self
    {
        $rows = ScmStandingRule::whereNull('school_year_id')->orWhere('school_year_id', $schoolYearId)
            ->orderByRaw('school_year_id IS NULL DESC') // global first, SY-specific overrides
            ->get();

        $values = [];
        foreach ($rows as $row) {
            $values[$row->key] = (float) $row->value;
        }

        return new self($values);
    }
}

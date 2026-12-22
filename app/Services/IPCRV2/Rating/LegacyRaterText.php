<?php

namespace App\Services\IPCRV2\Rating;

use App\Models\IPCRV2\IpcrRaterRule;
use App\Models\WorkDistributionPlan;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The free-text "Rated By" on work plans, and which plans still need a rater chosen. A plan reached through teaching
 * or research load, a designation or a committee already follows the chain, so bulk mapping leaves it alone: a rule
 * on it would override the chain. Its rater can still be set one plan at a time on the work plan form.
 */
class LegacyRaterText
{
    private const CHAIN_LOADS = ['teaching', 'research'];

    private const CHAIN_PIVOTS = [
        'designation_work_distribution_plan',
        'designation_category_work_distribution_plan',
        'committee_work_distribution_plan',
        'faculty_committee_assignment_work_distribution_plan',
    ];

    /** Spellings that differ only in case or surrounding spaces are one value. */
    public static function key(string $text): string
    {
        return Str::lower(trim($text));
    }

    /** Every plan with a "Rated By" value, each marked `covered` (follows the chain) and `mapped` (has a rule). */
    public static function plans(): Collection
    {
        $covered = WorkDistributionPlan::whereIn('load_source', self::CHAIN_LOADS)->pluck('id');
        foreach (self::CHAIN_PIVOTS as $table) {
            $covered = $covered->merge(DB::table($table)->pluck('work_distribution_plan_id'));
        }
        $covered = $covered->flip();
        $mapped = IpcrRaterRule::where('match_type', 'work_plan')->pluck('match_id')->flip();

        return WorkDistributionPlan::whereNotNull('rated_by')->get(['id', 'rated_by'])
            ->filter(fn ($plan) => trim($plan->rated_by) !== '')
            ->map(fn ($plan) => (object) [
                'id' => $plan->id,
                'text' => trim($plan->rated_by),
                'covered' => $covered->has($plan->id),
                'mapped' => $mapped->has($plan->id),
            ])->values();
    }

    /** Plans that still need a rater chosen. */
    public static function unmapped(): Collection
    {
        return self::plans()->reject(fn ($plan) => $plan->covered || $plan->mapped)->values();
    }
}

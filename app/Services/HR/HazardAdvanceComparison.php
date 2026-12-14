<?php

namespace App\Services\HR;

use App\Models\HR\HazardPeriodReview;

/** What changed between the endorsed advance computation of a period and its actual figures. */
class HazardAdvanceComparison
{
    /**
     * @param  array{non_teaching: \Illuminate\Support\Collection, teaching: \Illuminate\Support\Collection}  $actual
     * @return list<array{user_id:int,name:string,advance_days:?float,actual_days:?float,advance_rate:?float,actual_rate:?float}>|null
     *         null when the period has no endorsed advance
     */
    public function differences(string $from, string $to, array $actual): ?array
    {
        $advance = HazardPeriodReview::forPeriod($from, $to, HazardPeriodReview::ADVANCE)
            ->where('status', HazardPeriodReview::ENDORSED)->first();
        if (! $advance || ! isset($advance->snapshot['sections'])) {
            return null;
        }

        $was = collect($advance->snapshot['sections']['non_teaching'] ?? [])
            ->concat($advance->snapshot['sections']['teaching'] ?? [])->keyBy('user_id');
        $now = collect($actual['non_teaching'])->concat($actual['teaching'])->keyBy('user_id');
        $days = fn (?array $r) => $r === null ? null : (float) ($r['low_days'] ?? $r['high_days'] ?? 0);
        $rate = fn (?array $r) => $r === null ? null : (float) $r['rate'];

        return $was->keys()->merge($now->keys())->unique()
            ->map(fn ($id) => [
                'user_id'      => (int) $id,
                'name'         => $now->get($id)['name'] ?? $was->get($id)['name'],
                'advance_days' => $days($was->get($id)),
                'actual_days'  => $days($now->get($id)),
                'advance_rate' => $rate($was->get($id)),
                'actual_rate'  => $rate($now->get($id)),
            ])
            ->filter(fn ($r) => $r['advance_days'] !== $r['actual_days'] || $r['advance_rate'] !== $r['actual_rate'])
            ->sortBy('name')->values()->all();
    }
}

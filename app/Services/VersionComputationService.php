<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Derives the mechanical 2.xx.yyy version number for a new release.
 *
 * xx = cumulative count of curated feature bullets shipped since the given
 * major epoch began. yyy = cumulative count of curated fix + improvement
 * bullets. "Cumulative" means summed across every app_versions row whose
 * version starts with "{major}." — never reset, only grows.
 *
 * See docs/superpowers/specs/2026-09-22-changelog-versioning-design.md §3.
 */
class VersionComputationService
{
    /**
     * @param  array{features?: array, fixes?: array, improvements?: array}  $changes
     * @return array{version: string, cumulative_features: int, cumulative_fixes: int}
     */
    public function nextVersion(int $major, array $changes): array
    {
        [$priorFeatures, $priorFixes] = $this->cumulativeCounts($major);

        $cumulativeFeatures = $priorFeatures + count($changes['features'] ?? []);
        $cumulativeFixes = $priorFixes
            + count($changes['fixes'] ?? [])
            + count($changes['improvements'] ?? []);

        return [
            'version' => sprintf('%d.%02d.%03d', $major, $cumulativeFeatures, $cumulativeFixes),
            'cumulative_features' => $cumulativeFeatures,
            'cumulative_fixes' => $cumulativeFixes,
        ];
    }

    /**
     * @return array{0: int, 1: int} [cumulativeFeatures, cumulativeFixes]
     */
    private function cumulativeCounts(int $major): array
    {
        $rows = DB::table('app_versions')
            ->where('version', 'like', $major.'.%')
            ->get(['changes']);

        $features = 0;
        $fixes = 0;

        foreach ($rows as $row) {
            $changes = $row->changes ? json_decode($row->changes, true) : [];
            $features += count($changes['features'] ?? []);
            $fixes += count($changes['fixes'] ?? []) + count($changes['improvements'] ?? []);
        }

        return [$features, $fixes];
    }
}

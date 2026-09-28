<?php

namespace App\Console\Commands\Registrar;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;

class FetchPhBoundariesCommand extends Command
{
    protected $signature = 'registrar:fetch-ph-boundaries';

    protected $description = 'Downloads and bundles Philippines province/city boundary GeoJSON for the Registrar Analytics geographic map (a one-time/occasional data-refresh command — not run on every deploy, and not called at runtime)';

    // Source: faeldon/philippines-json-maps (MIT License), PSGC 2023 edition, "lowres" resolution.
    //
    // The repo's adm-level codes (adm1_psgc/adm2_psgc/adm3_psgc) are NOT this app's
    // psgc_*.code strings with a digit appended — they're the PSGC code read as a plain
    // *integer* (leading zeros dropped), which only coincides with naive zero-padding
    // for two-digit region numbers. Region codes are safely computed as intval(code)*10
    // (verified against the repo's actual file list for 16 of 17 regions — region 15,
    // BARMM, has no boundary file in this dataset and is skipped). Province and city
    // codes have a different internal digit layout entirely and are NOT computed here —
    // instead, once a region file is fetched, each of ITS provinces' real adm2_psgc is
    // read directly from the parsed content and used verbatim to fetch that province's
    // city file. This avoids guessing a second, more complex encoding.
    private const BASE_URL = 'https://raw.githubusercontent.com/faeldon/philippines-json-maps/master/2023/geojson';

    private const REGION_CODES = [
        '010000000', '020000000', '030000000', '040000000', '050000000',
        '060000000', '070000000', '080000000', '090000000', '100000000',
        '110000000', '120000000', '130000000', '140000000', '150000000',
        '160000000', '170000000', '190000000',
    ];

    public function handle(): int
    {
        $outputDir = public_path('data/ph-boundaries');
        File::ensureDirectoryExists($outputDir);
        File::ensureDirectoryExists("{$outputDir}/cities");

        $provincesByNameKey = DB::table('psgc_provinces')
            ->where('type', 'province')
            ->get(['code', 'name'])
            ->keyBy(fn ($p) => $this->normalizeName($p->name));

        $this->info('Fetching national regions (region code -> file code is intval(code)*10)...');
        $features = [];
        foreach (self::REGION_CODES as $regionCode) {
            $geojsonCode = (string) ((int) $regionCode * 10);
            $response = $this->fetchWithRetry(self::BASE_URL . "/regions/lowres/provdists-region-{$geojsonCode}.0.001.json");
            if (! $response) {
                $this->warn("  skip region {$regionCode} (file code {$geojsonCode}): not found");
                continue;
            }
            $features = array_merge($features, $response->json('features') ?? []);
        }

        // Enrich each province feature with our own psgc_provinces.code, matched by
        // name, so the frontend can read it directly with no further computation.
        $matchedProvinces = [];
        foreach ($features as &$feature) {
            $nameKey = $this->normalizeName($feature['properties']['adm2_en'] ?? '');
            $ours = $provincesByNameKey->get($nameKey);
            if ($ours) {
                $feature['properties']['our_code'] = $ours->code;
                $matchedProvinces[$ours->code] = (string) $feature['properties']['adm2_psgc'];
            }
        }
        unset($feature);

        File::put("{$outputDir}/provinces.geojson", json_encode([
            'type'     => 'FeatureCollection',
            'features' => $features,
        ]));
        $this->info('  wrote provinces.geojson with '.count($features).' features ('.count($matchedProvinces).' matched to our psgc_provinces).');

        $this->info('Fetching city/municipality boundaries for '.count($matchedProvinces).' matched provinces...');

        $citiesByProvince = DB::table('psgc_cities')
            ->whereIn('province_code', array_keys($matchedProvinces))
            ->get(['code', 'name', 'province_code'])
            ->groupBy('province_code')
            ->map(fn ($rows) => $rows->keyBy(fn ($c) => $this->normalizeName($c->name)));

        $fetched = 0;
        foreach ($matchedProvinces as $ourCode => $realAdm2Psgc) {
            $response = $this->fetchWithRetry(self::BASE_URL . "/provdists/lowres/municities-provdist-{$realAdm2Psgc}.0.001.json");
            if (! $response) {
                $this->warn("  skip province {$ourCode} (file code {$realAdm2Psgc}): not found");
                continue;
            }

            $cityFeatures = $response->json('features') ?? [];
            $cityNameKeys = $citiesByProvince->get($ourCode, collect());
            foreach ($cityFeatures as &$cityFeature) {
                $nameKey = $this->normalizeName($cityFeature['properties']['adm3_en'] ?? '');
                $ours = $cityNameKeys->get($nameKey);
                if ($ours) {
                    $cityFeature['properties']['our_code'] = $ours->code;
                }
            }
            unset($cityFeature);

            File::put("{$outputDir}/cities/{$ourCode}.geojson", json_encode([
                'type'     => 'FeatureCollection',
                'features' => $cityFeatures,
            ]));
            $fetched++;
        }

        $this->info("  wrote {$fetched} city boundary files.");
        $this->info('Done. Commit public/data/ph-boundaries/ to git — these are static assets, not fetched live at runtime.');

        return self::SUCCESS;
    }

    /** GitHub's raw content CDN occasionally 404s a valid path under rapid sequential requests — one retry after a short pause clears it. */
    private function fetchWithRetry(string $url): mixed
    {
        foreach ([0, 1] as $attempt) {
            if ($attempt > 0) {
                usleep(300_000);
            }
            $response = Http::timeout(30)->get($url);
            if ($response->ok()) {
                return $response;
            }
        }

        return null;
    }

    private function normalizeName(string $name): string
    {
        return strtoupper(trim($name));
    }
}

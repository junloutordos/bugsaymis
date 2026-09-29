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

    // Independent Highly Urbanized Cities — administratively separate from
    // their geographic province — that the free faeldon/philippines-json-maps
    // dataset omits entirely from its province-grouped municipality files
    // (confirmed empirically 2026-09-29: absent from Agusan del Norte, Iloilo,
    // Negros Occidental, South Cotabato, Misamis Oriental's files; "component"
    // cities like Cabadbaran/Digos/Silay are unaffected and fetch normally).
    // Patched in separately from OpenStreetMap via Nominatim so they render as
    // filled polygons like every other city, not just a marker.
    private const MISSING_HUCS = [
        '160202000' => 'Butuan City, Philippines',
        '063022000' => 'Iloilo City, Philippines',
        '064501000' => 'Bacolod City, Philippines',
        '126303000' => 'General Santos City, Philippines',
        '104305000' => 'Cagayan de Oro City, Philippines',
    ];

    private const NOMINATIM_URL = 'https://nominatim.openstreetmap.org/search';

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

            $matchedCodes = collect($cityFeatures)->pluck('properties.our_code')->filter()->all();
            foreach (self::MISSING_HUCS as $hucCode => $hucQuery) {
                if (in_array($hucCode, $matchedCodes, true)) {
                    continue; // already present this run — dataset caught up
                }
                if (! DB::table('psgc_cities')->where('code', $hucCode)->where('province_code', $ourCode)->exists()) {
                    continue; // this HUC doesn't belong to this province
                }

                $feature = $this->fetchHucPolygon($hucCode, $hucQuery);
                if ($feature) {
                    $cityFeatures[] = $feature;
                    $this->info("    patched in missing HUC boundary: {$hucQuery}");
                } else {
                    $this->warn("    could not fetch HUC boundary from Nominatim: {$hucQuery}");
                }
            }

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

    /**
     * Fetches a single city's real administrative boundary from Nominatim
     * (OpenStreetMap) and wraps it as a GeoJSON Feature matching the shape
     * the frontend already expects (adm3_en + our_code). Nominatim's usage
     * policy caps this at ~1 request/second — acceptable here since this
     * command runs occasionally/manually, never at request-time.
     */
    private function fetchHucPolygon(string $cityCode, string $query): ?array
    {
        usleep(1_100_000);

        $response = Http::withHeaders([
            'User-Agent' => 'BugSayMis-CRCMIS/1.0 (Registrar Analytics boundary data one-time fetch; PSHS-CRC)',
        ])->timeout(30)->get(self::NOMINATIM_URL, [
            'q'               => $query,
            'format'          => 'jsonv2',
            'polygon_geojson' => 1,
            'limit'           => 1,
        ]);

        if (! $response->ok()) {
            return null;
        }

        $geometry = $response->json('0.geojson');
        if (! $geometry || ! in_array($geometry['type'] ?? null, ['Polygon', 'MultiPolygon'], true)) {
            return null;
        }

        return [
            'type'       => 'Feature',
            'properties' => [
                'adm3_en'  => DB::table('psgc_cities')->where('code', $cityCode)->value('name'),
                'our_code' => $cityCode,
                'source'   => 'nominatim',
            ],
            'geometry' => $geometry,
        ];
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

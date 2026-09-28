<?php

namespace Tests\Feature\Registrar;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class FetchPhBoundariesCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        File::deleteDirectory(public_path('data/ph-boundaries'));
        parent::tearDown();
    }

    public function test_command_matches_provinces_by_name_and_writes_enriched_geojson(): void
    {
        DB::table('psgc_provinces')->insert([
            'code' => '160200000', 'name' => 'Agusan Del Norte', 'region_code' => '160000000', 'type' => 'province',
        ]);
        DB::table('psgc_cities')->insert([
            'code' => '160201000', 'name' => 'Buenavista', 'province_code' => '160200000', 'region_code' => '160000000',
        ]);

        // Region 16's file code is intval('160000000') * 10 = 1600000000.
        Http::fake([
            '*/regions/lowres/provdists-region-1600000000.0.001.json' => Http::response([
                'type' => 'FeatureCollection',
                'features' => [[
                    'type' => 'Feature',
                    'properties' => ['adm2_psgc' => 1600200000, 'adm2_en' => 'Agusan del Norte'],
                    'geometry' => null,
                ]],
            ], 200),
            // The city file is fetched using the REAL adm2_psgc read from the region
            // response above (1600200000), not a computed code.
            '*/provdists/lowres/municities-provdist-1600200000.0.001.json' => Http::response([
                'type' => 'FeatureCollection',
                'features' => [[
                    'type' => 'Feature',
                    'properties' => ['adm3_psgc' => 1600201000, 'adm3_en' => 'Buenavista'],
                    'geometry' => null,
                ]],
            ], 200),
            // Every other region has no feature to merge.
            '*/regions/lowres/*' => Http::response(['type' => 'FeatureCollection', 'features' => []], 200),
        ]);

        $this->artisan('registrar:fetch-ph-boundaries')->assertExitCode(0);

        $provinces = json_decode(File::get(public_path('data/ph-boundaries/provinces.geojson')), true);
        $this->assertCount(1, $provinces['features']);
        $this->assertSame('160200000', $provinces['features'][0]['properties']['our_code']);

        $this->assertFileExists(public_path('data/ph-boundaries/cities/160200000.geojson'));
        $cities = json_decode(File::get(public_path('data/ph-boundaries/cities/160200000.geojson')), true);
        $this->assertCount(1, $cities['features']);
        $this->assertSame('160201000', $cities['features'][0]['properties']['our_code']);
    }

    public function test_command_skips_unmatched_provinces_and_missing_files_without_failing(): void
    {
        DB::table('psgc_provinces')->insert([
            'code' => '999900000', 'name' => 'Nonexistent Province', 'region_code' => '160000000', 'type' => 'province',
        ]);

        Http::fake([
            '*' => Http::response('', 404),
        ]);

        $this->artisan('registrar:fetch-ph-boundaries')->assertExitCode(0);

        $provinces = json_decode(File::get(public_path('data/ph-boundaries/provinces.geojson')), true);
        $this->assertCount(0, $provinces['features']);
        $this->assertFileDoesNotExist(public_path('data/ph-boundaries/cities/999900000.geojson'));
    }
}

<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AppVersionsCurrentEntryTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_current_production_version_is_2_69_082(): void
    {
        $row = DB::table('app_versions')->where('is_current', true)->first();

        $this->assertNotNull($row);
        $this->assertSame('2.69.082', $row->version);

        $changes = json_decode($row->changes, true);
        $this->assertCount(2, $changes['features']);
        $this->assertCount(1, $changes['fixes']);
        $this->assertCount(0, $changes['improvements']);
    }

    public function test_only_one_row_is_marked_current(): void
    {
        $this->assertSame(1, DB::table('app_versions')->where('is_current', true)->count());
    }

    public function test_composer_json_matches_the_current_version(): void
    {
        $composer = json_decode(file_get_contents(base_path('composer.json')), true);
        $this->assertSame('2.69.082', $composer['version']);
    }
}

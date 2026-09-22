<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AppVersionsCurrentEntryTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_current_production_version_is_2_57_076(): void
    {
        $row = DB::table('app_versions')->where('is_current', true)->first();

        $this->assertNotNull($row);
        $this->assertSame('2.57.076', $row->version);

        $changes = json_decode($row->changes, true);
        $this->assertCount(16, $changes['features']);
        $this->assertCount(18, $changes['fixes']);
        $this->assertCount(9, $changes['improvements']);
    }

    public function test_only_one_row_is_marked_current(): void
    {
        $this->assertSame(1, DB::table('app_versions')->where('is_current', true)->count());
    }

    public function test_composer_json_matches_the_current_version(): void
    {
        $composer = json_decode(file_get_contents(base_path('composer.json')), true);
        $this->assertSame('2.57.076', $composer['version']);
    }
}

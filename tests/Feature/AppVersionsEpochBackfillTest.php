<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AppVersionsEpochBackfillTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_four_historical_entries_are_renumbered_into_epoch_2(): void
    {
        $versions = DB::table('app_versions')->pluck('version')->all();

        $this->assertContains('2.19.026', $versions);
        $this->assertContains('2.25.030', $versions);
        $this->assertContains('2.28.030', $versions);
        $this->assertContains('2.41.049', $versions);

        $this->assertNotContains('1.0.0', $versions);
        $this->assertNotContains('2.0.0', $versions);
        $this->assertNotContains('2.1.0', $versions);
        $this->assertNotContains('3.0.0', $versions);
    }

    public function test_renumbering_preserves_the_curated_bullet_content(): void
    {
        $row = DB::table('app_versions')->where('version', '2.41.049')->first();

        $this->assertNotNull($row);
        $changes = json_decode($row->changes, true);
        $this->assertCount(13, $changes['features']);
        $this->assertCount(15, $changes['fixes']);
        $this->assertCount(4, $changes['improvements']);
    }
}

<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AppVersionsCurrentEntryTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_current_production_version_is_2_71_088(): void
    {
        $row = DB::table('app_versions')->where('is_current', true)->first();

        $this->assertNotNull($row);
        $this->assertSame('2.71.088', $row->version);

        $changes = json_decode($row->changes, true);
        $this->assertCount(1, $changes['features']);
        $this->assertCount(0, $changes['fixes']);
        $this->assertCount(0, $changes['improvements']);
    }

    public function test_the_current_release_carries_the_meetings_preview_notice(): void
    {
        $changes = json_decode(DB::table('app_versions')->where('is_current', true)->value('changes'), true);

        $this->assertSame('Preview', $changes['preview']['label']);
        $this->assertSame('Meeting Recorder & Minutes', $changes['preview']['title']);
        $this->assertNotEmpty($changes['preview']['note']);
        $this->assertCount(6, $changes['preview']['details']);
        // The pilot-testing promise the notice makes about audio must match the shipped retention config.
        $details = implode(' ', $changes['preview']['details']);
        $this->assertStringContainsString(config('meetings.audio_retention_days_after_approval').' days after approval', $details);
        $this->assertStringContainsString(config('meetings.audio_retention_days_unapproved').' days if never approved', $details);
    }

    public function test_only_one_row_is_marked_current(): void
    {
        $this->assertSame(1, DB::table('app_versions')->where('is_current', true)->count());
    }

    public function test_composer_json_matches_the_current_version(): void
    {
        $composer = json_decode(file_get_contents(base_path('composer.json')), true);
        $this->assertSame('2.71.088', $composer['version']);
    }
}

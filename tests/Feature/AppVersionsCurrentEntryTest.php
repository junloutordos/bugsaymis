<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AppVersionsCurrentEntryTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_current_production_version_is_2_253_466(): void
    {
        $row = DB::table('app_versions')->where('is_current', true)->first();

        $this->assertNotNull($row);
        $this->assertSame('2.253.466', $row->version);

        $changes = json_decode($row->changes, true);
        $this->assertCount(1, $changes['features']);
        $this->assertCount(4, $changes['fixes']);
        $this->assertCount(3, $changes['improvements']);
    }

    public function test_the_meetings_release_keeps_its_preview_notice(): void
    {
        $changes = json_decode(DB::table('app_versions')->where('version', '2.71.088')->value('changes'), true);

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
        $this->assertSame('2.253.466', $composer['version']);
    }

    public function test_release_slides_point_at_real_screenshots_and_routes(): void
    {
        foreach (['2.227.394' => 5, '2.233.410' => 3, '2.236.417' => 3, '2.239.424' => 4, '2.242.433' => 4, '2.244.438' => 3, '2.246.444' => 3, '2.248.448' => 3, '2.250.452' => 4, '2.252.458' => 4, '2.253.466' => 2] as $version => $count) {
            $this->assertReleaseSlides($version, $count);
        }
    }

    private function assertReleaseSlides(string $version, int $count): void
    {
        $row = DB::table('app_versions')->where('version', $version)->first();
        $slides = json_decode($row->highlights, true);

        $this->assertCount($count, $slides);
        foreach ($slides as $slide) {
            $this->assertFileExists(public_path($slide['image']));
            $this->assertFileExists(public_path(preg_replace('/\\.webp$/', '.jpg', $slide['image'])), 'Email needs a JPEG twin');
            if (! empty($slide['route'])) {
                $this->assertTrue(\Illuminate\Support\Facades\Route::has($slide['route']), 'Unknown route '.$slide['route']);
            }
            $this->assertNotEmpty($slide['title']);
        }
    }
}

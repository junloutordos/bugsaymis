<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ReleaseChangelogCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_inserts_a_new_current_version_and_writes_composer_json(): void
    {
        $composerPath = base_path('composer.json');
        $original = file_get_contents($composerPath);

        try {
            $this->artisan('changelog:release', [
                'major' => 2,
                'remarks' => 'Test release',
                '--feature' => ['New thing'],
                '--fix' => ['Fixed thing'],
            ])->assertExitCode(0);

            $row = DB::table('app_versions')->where('is_current', true)->first();
            $this->assertNotNull($row);
            $this->assertSame('Test release', $row->remarks);
            $this->assertTrue((bool) $row->is_visible);

            $changes = json_decode($row->changes, true);
            $this->assertSame(['New thing'], $changes['features']);
            $this->assertSame(['Fixed thing'], $changes['fixes']);

            $composer = json_decode(file_get_contents($composerPath), true);
            $this->assertSame($row->version, $composer['version']);
        } finally {
            file_put_contents($composerPath, $original);
        }
    }

    public function test_it_fails_with_no_bullets_provided(): void
    {
        $this->artisan('changelog:release', [
            'major' => 2,
            'remarks' => 'Empty release',
        ])->assertExitCode(1);

        $this->assertSame(0, DB::table('app_versions')->where('remarks', 'Empty release')->count());
    }

    public function test_it_stores_an_optional_preview_block_alongside_the_bullets(): void
    {
        $composerPath = base_path('composer.json');
        $original = file_get_contents($composerPath);

        try {
            $this->artisan('changelog:release', [
                'major' => 2,
                'remarks' => 'Preview release',
                '--feature' => ['Meeting Recorder'],
                '--preview-title' => 'Meeting Recorder & Minutes',
                '--preview-note' => 'Pilot testing only.',
                '--preview-detail' => ['Record from the REC button.', 'Minutes are AI-drafted.'],
            ])->assertExitCode(0);

            $changes = json_decode(DB::table('app_versions')->where('is_current', true)->value('changes'), true);
            $this->assertSame(['Meeting Recorder'], $changes['features']);
            // assertEquals: MySQL's JSON column does not preserve object key order
            $this->assertEquals([
                'label' => 'Preview',
                'title' => 'Meeting Recorder & Minutes',
                'note' => 'Pilot testing only.',
                'details' => ['Record from the REC button.', 'Minutes are AI-drafted.'],
            ], $changes['preview']);
        } finally {
            file_put_contents($composerPath, $original);
        }
    }

    public function test_a_release_without_preview_options_has_no_preview_key(): void
    {
        $composerPath = base_path('composer.json');
        $original = file_get_contents($composerPath);

        try {
            $this->artisan('changelog:release', ['major' => 2, 'remarks' => 'Plain', '--fix' => ['A fix']])->assertExitCode(0);

            $changes = json_decode(DB::table('app_versions')->where('is_current', true)->value('changes'), true);
            $this->assertArrayNotHasKey('preview', $changes);
        } finally {
            file_put_contents($composerPath, $original);
        }
    }

    public function test_preview_details_without_a_title_and_note_are_refused_and_nothing_is_inserted(): void
    {
        $this->artisan('changelog:release', [
            'major' => 2,
            'remarks' => 'Half preview',
            '--feature' => ['Thing'],
            '--preview-detail' => ['Only a detail'],
        ])->assertExitCode(1);

        $this->assertSame(0, DB::table('app_versions')->where('remarks', 'Half preview')->count());
    }
}

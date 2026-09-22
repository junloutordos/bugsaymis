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
}

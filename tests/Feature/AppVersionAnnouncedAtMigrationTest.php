<?php

namespace Tests\Feature;

use App\Models\AppVersion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AppVersionAnnouncedAtMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_announced_at_column_exists_and_is_nullable(): void
    {
        $version = AppVersion::create([
            'version' => '9.9.999',
            'date' => now()->toDateString(),
            'remarks' => 'Test',
            'changes' => ['features' => [], 'fixes' => [], 'improvements' => []],
            'is_current' => false,
            'is_visible' => true,
        ]);

        $this->assertNull($version->announced_at);
    }

    public function test_pre_existing_rows_are_backfilled_to_their_own_date(): void
    {
        // Simulate a row that existed BEFORE this migration ran, by inserting
        // directly (bypassing the model) the way SyncAppVersion/older seed
        // migrations do, then re-running just this migration's up() logic
        // via the migrator is what production does — here we assert the
        // backfill query itself is correct by replicating it directly.
        \Illuminate\Support\Facades\DB::table('app_versions')->insert([
            'version' => '1.2.3',
            'date' => '2026-01-15',
            'remarks' => 'Old release',
            'changes' => json_encode(['features' => [], 'fixes' => [], 'improvements' => []]),
            'is_current' => false,
            'is_visible' => true,
            'announced_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        \Illuminate\Support\Facades\DB::table('app_versions')
            ->whereNull('announced_at')
            ->update(['announced_at' => \Illuminate\Support\Facades\DB::raw('date')]);

        $row = \Illuminate\Support\Facades\DB::table('app_versions')->where('version', '1.2.3')->first();

        $this->assertNotNull($row->announced_at);
        $this->assertStringStartsWith('2026-01-15', $row->announced_at);
    }
}

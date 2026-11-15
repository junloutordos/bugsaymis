<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Hotfix release: Dyna's voice screen shows its reply as it speaks, and the voice picker moves to the bottom bar.
 *
 * xx = 172 (prior, from 2.172.281) + 1 new feature = 173.
 * yyy = 281 (prior) + 1 feature + 0 fixes + 1 improvement = 283.
 *
 * Runs as a pre-deploy migration (blue-green safety). Guarded so a partial/re-run is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.173.283')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.173.283',
            'date' => '2026-11-15',
            'remarks' => 'Dyna now shows its spoken reply on screen as it talks, and you choose its voice from the voice controls',
            'changes' => json_encode([
                'features' => [
                    'When you talk to Dyna, its reply now appears on screen word by word as it speaks, with your own question shown above it',
                ],
                'fixes' => [],
                'improvements' => [
                    'Dyna\'s voice choice moved to the voice controls at the bottom of the voice screen, next to mute and captions',
                ],
            ]),
            'is_current' => true,
            'is_visible' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('app_versions')->where('version', '2.173.283')->delete();
        DB::table('app_versions')->where('version', '2.172.281')->update(['is_current' => true]);
    }
};

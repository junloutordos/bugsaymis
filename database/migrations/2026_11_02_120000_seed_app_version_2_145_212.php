<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Guided Help & Report: problems are checked first, so MIS only receives real system errors.
 *
 * xx = 144 (prior, from 2.144.211) + 1 new feature = 145.
 * yyy = 211 (prior) + 0 fixes + 1 improvement = 212.
 *
 * Runs as a pre-deploy migration (blue-green safety) so the curated row already exists in the production DB
 * before the new container's app:version-sync boots. Guarded so a partial/re-run is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.145.212')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.145.212',
            'date' => '2026-11-02',
            'remarks' => 'Guided Help & Report: your problem is checked first, so only real system errors reach the MIS team',
            'changes' => json_encode([
                'features' => [
                    'Help & Report: a guided helper now checks what went wrong before a report is sent. Mistakes you can fix yourself, missing access and lost connections get a plain explanation, and real system errors go to the MIS team already analysed with a suggested fix',
                ],
                'fixes' => [],
                'improvements' => [
                    'My Error Reports: each report now shows its progress from received to fixed, and you can join a report that someone else already filed with one tap',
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
        DB::table('app_versions')->where('version', '2.145.212')->delete();
        DB::table('app_versions')->where('version', '2.144.211')->update(['is_current' => true]);
    }
};

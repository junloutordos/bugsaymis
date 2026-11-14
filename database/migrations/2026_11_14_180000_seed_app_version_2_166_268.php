<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Administrators can view Atlas as another employee or student, with a rehearsal mode for signing.
 *
 * xx = 165 (prior, from 2.165.267) + 1 new feature = 166.
 * yyy = 267 (prior) + 1 feature + 0 fixes + 0 improvements = 268.
 *
 * Runs as a pre-deploy migration (blue-green safety) so the curated row already exists in the production DB
 * before the new container's app:version-sync boots. Guarded so a partial/re-run is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.166.268')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.166.268',
            'date' => '2026-11-14',
            'remarks' => 'Administrators can now view Atlas exactly as an employee or a student sees it, to reproduce a reported problem without changing anyone\'s role',
            'changes' => json_encode([
                'features' => [
                    'View as another user (Administrators only): open Atlas as a chosen employee or student, for up to 60 minutes and with a reason, to reproduce an error or check what a role can do without creating a test account or changing a real one. Everything done in a session is recorded in the Audit Logs under that person\'s name with the Administrator\'s beside it, no email or push notification is sent from a session, and signing or approving with a PIN runs as a rehearsal that is rolled back so nothing is signed in anyone\'s name',
                ],
                'fixes' => [],
                'improvements' => [],
            ]),
            'is_current' => true,
            'is_visible' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('app_versions')->where('version', '2.166.268')->delete();
        DB::table('app_versions')->where('version', '2.165.267')->update(['is_current' => true]);
    }
};

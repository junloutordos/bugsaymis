<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Curates the Document Tracking external/internal registers and routing slip release.
 *
 * xx = 133 (prior, from 2.133.195) + 1 new feature = 134.
 * yyy = 195 (prior) + 1 fix + 1 improvement = 197.
 *
 * Runs as a pre-deploy migration (blue-green safety) so the curated row already exists in the production DB
 * before the new container's app:version-sync boots. Guarded so a partial/re-run is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('app_versions')->where('version', '2.134.197')->exists()) {
            return;
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => '2.134.197',
            'date' => '2026-10-29',
            'remarks' => 'Document Tracking now keeps internal and external documents apart, and Records encodes the routing slip annotations',
            'changes' => json_encode([
                'features' => [
                    'Document Tracking: internal and external documents now have separate lists, each with For My Action, Pending and Completed tabs. Pending external documents show where they are (with OCD, for dispatch, or with recipients) and how many days they have waited, and anyone an external document was dispatched to can find it in their list',
                ],
                'fixes' => [
                    'Weekly Assessment Tracker: signatory names now print in the same format as the class record, with the signature line removed and titles kept as typed',
                ],
                'improvements' => [
                    'Document Tracking: the OCD now only scans and uploads the annotated routing slip, and Records types the actions and instructions from it before dispatching',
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
        DB::table('app_versions')->where('version', '2.134.197')->delete();
        DB::table('app_versions')->where('version', '2.133.195')->update(['is_current' => true]);
    }
};

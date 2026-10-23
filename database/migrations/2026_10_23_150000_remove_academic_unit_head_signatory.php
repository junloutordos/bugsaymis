<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// The Academic Unit Head is now derived per form from Faculty Loading → Academic Units, so the typed-name
// signatory added in 2026_10_23_130000 is not needed. Old code that still reads signatories tolerates the row missing.
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('scm_signatories')) {
            DB::table('scm_signatories')->where('role_key', 'academic_unit_head')->delete();
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('scm_signatories') && ! DB::table('scm_signatories')->where('role_key', 'academic_unit_head')->exists()) {
            DB::table('scm_signatories')->insert([
                'role_key' => 'academic_unit_head', 'display_name' => '', 'title' => 'Academic Unit Head',
                'sort' => max(100, ((int) DB::table('scm_signatories')->max('sort')) + 1), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }
};

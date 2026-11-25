<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Controlled form PSHS-00-F-HRU-16: gate passes filed before this release keep printing on Rev1; every pass
 * filed afterwards is stamped 'rev2' at filing. A pass without a stamp is read as Rev1, so a pass filed by
 * old code while both versions run side by side still prints on the old form. Additive (nullable column).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gatepass', function (Blueprint $table) {
            $table->string('form_rev', 10)->nullable()->after('unit_head_acted_at');
        });

        DB::table('gatepass')->whereNull('form_rev')->update(['form_rev' => 'rev1']);
    }

    public function down(): void
    {
        Schema::table('gatepass', function (Blueprint $table) {
            $table->dropColumn('form_rev');
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employee_functions', function (Blueprint $table) {
            // auto      = shares whatever is left of the 100% pool equally (default)
            // by_units  = Core rows synced from faculty loading, proportional to load units
            // locked    = a weight someone typed in; the sync and the balancer never change it
            $table->string('weight_mode', 12)->default('auto')->after('weight_percent');
        });

        // Existing rows keep today's weights: typed-in Core weights become locked, synced Core rows stay unit-based.
        DB::table('employee_functions')
            ->where('function_type', 'core')->whereNotNull('weight_percent')->whereNull('sync_source_key')
            ->update(['weight_mode' => 'locked']);
        DB::table('employee_functions')
            ->where('function_type', 'core')->whereNotNull('weight_percent')->whereNotNull('sync_source_key')
            ->update(['weight_mode' => 'by_units']);
        DB::table('employee_functions')
            ->where('function_type', 'support')->whereNotNull('weight_percent')
            ->update(['weight_mode' => 'locked']);
    }

    public function down(): void
    {
        Schema::table('employee_functions', function (Blueprint $table) {
            $table->dropColumn('weight_mode');
        });
    }
};

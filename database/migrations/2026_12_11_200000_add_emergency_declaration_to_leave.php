<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The emergency box on a leave filing (additive: old code ignores both columns).
 * A null setting follows the notice period (required where there is one, otherwise off), which is how the
 * form behaved before; Wellness Leave has no notice period and is set to required.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leave_types', function (Blueprint $table) {
            $table->string('emergency_declaration', 10)->nullable()->after('allows_late_filing')
                ->comment('off | optional | required; null = required when there is a notice period, else off');
        });

        Schema::table('leave_applications', function (Blueprint $table) {
            $table->boolean('emergency_declared')->default(false)->after('filing_flag')
                ->comment('The filer ticked the emergency box');
        });

        DB::table('leave_types')->where('code', 'WL')->update(['emergency_declaration' => 'required']);
    }

    public function down(): void
    {
        Schema::table('leave_applications', function (Blueprint $table) {
            $table->dropColumn('emergency_declared');
        });
        Schema::table('leave_types', function (Blueprint $table) {
            $table->dropColumn('emergency_declaration');
        });
    }
};

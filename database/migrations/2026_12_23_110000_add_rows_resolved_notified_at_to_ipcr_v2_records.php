<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('ipcr_v2_records', 'rows_resolved_notified_at')) {
            Schema::table('ipcr_v2_records', fn (Blueprint $table) => $table->timestamp('rows_resolved_notified_at')->nullable()->after('rating_rules_version'));
        }
    }

    public function down(): void
    {
        Schema::table('ipcr_v2_records', fn (Blueprint $table) => $table->dropColumn('rows_resolved_notified_at'));
    }
};

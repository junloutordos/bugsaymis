<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ipcr_v2_support_items', function (Blueprint $table) {
            $table->decimal('weight_percent', 5, 2)->nullable()->after('output_outcome'); // output_outcome added by 2026_09_10_160100
        });
    }

    public function down(): void
    {
        Schema::table('ipcr_v2_support_items', function (Blueprint $table) {
            $table->dropColumn('weight_percent');
        });
    }
};

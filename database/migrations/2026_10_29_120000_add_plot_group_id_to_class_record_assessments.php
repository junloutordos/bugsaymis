<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('class_record_assessments', function (Blueprint $table) {
            $table->char('plot_group_id', 36)->nullable()->after('sort_order');
            $table->index('plot_group_id', 'cra_plot_group_idx');
        });
    }

    public function down(): void
    {
        Schema::table('class_record_assessments', function (Blueprint $table) {
            $table->dropIndex('cra_plot_group_idx');
            $table->dropColumn('plot_group_id');
        });
    }
};

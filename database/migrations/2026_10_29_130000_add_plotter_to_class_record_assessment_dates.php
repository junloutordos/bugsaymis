<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('class_record_assessment_dates', function (Blueprint $table) {
            // Who plotted this date and whether it was an administrator entry or inside a coordinator-opened
            // revision window. NULL = plotted before this was tracked (the Plotting Monitoring report infers it).
            $table->unsignedBigInteger('plotted_by_id')->nullable()->after('plotted_at');
            $table->boolean('plotted_override')->nullable()->after('plotted_by_id');
        });
    }

    public function down(): void
    {
        Schema::table('class_record_assessment_dates', function (Blueprint $table) {
            $table->dropColumn(['plotted_by_id', 'plotted_override']);
        });
    }
};

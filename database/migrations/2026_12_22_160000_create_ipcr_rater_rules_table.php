<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Who rates whom on an IPCR, and which rating columns apply to a work plan. Additive only. */
return new class extends Migration
{
    public function up(): void
    {
        // Each step is skipped when already done, so a half-finished run can simply be repeated.
        if (! Schema::hasTable('ipcr_rater_rules')) {
            Schema::create('ipcr_rater_rules', function (Blueprint $table) {
                $table->id();
                $table->string('match_type', 30);
                $table->unsignedBigInteger('match_id')->default(0);
                $table->string('rater_type', 30);
                $table->string('rater_ref', 100)->nullable();
                $table->boolean('covers_teaching')->default(false);
                $table->boolean('is_active')->default(true);
                $table->timestamps();
                $table->unique(['match_type', 'match_id']);
            });
        }

        $after = 'success_indicator';
        foreach (['quality_applies', 'efficiency_applies', 'timeliness_applies'] as $column) {
            if (! Schema::hasColumn('work_distribution_plans', $column)) {
                Schema::table('work_distribution_plans', fn (Blueprint $table) => $table->boolean($column)->default(true)->after($after));
            }
            $after = $column;
        }
    }

    public function down(): void
    {
        Schema::table('work_distribution_plans', function (Blueprint $table) {
            $table->dropColumn(['quality_applies', 'efficiency_applies', 'timeliness_applies']);
        });
        Schema::dropIfExists('ipcr_rater_rules');
    }
};

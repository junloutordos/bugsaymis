<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Who rates whom on an IPCR, and which rating columns apply to a work plan. Additive only. */
return new class extends Migration
{
    public function up(): void
    {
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

        Schema::table('work_distribution_plans', function (Blueprint $table) {
            $table->boolean('quality_applies')->default(true)->after('success_indicator');
            $table->boolean('efficiency_applies')->default(true)->after('quality_applies');
            $table->boolean('timeliness_applies')->default(true)->after('efficiency_applies');
        });
    }

    public function down(): void
    {
        Schema::table('work_distribution_plans', function (Blueprint $table) {
            $table->dropColumn(['quality_applies', 'efficiency_applies', 'timeliness_applies']);
        });
        Schema::dropIfExists('ipcr_rater_rules');
    }
};

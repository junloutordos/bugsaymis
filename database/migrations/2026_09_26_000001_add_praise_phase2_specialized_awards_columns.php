<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('praise_committee_members', function (Blueprint $table) {
            $table->foreignId('award_type_id')->nullable()->after('user_id')
                ->constrained('praise_award_types')->cascadeOnDelete();
            $table->string('specialist_role')->nullable()->after('award_type_id');
        });

        DB::statement("ALTER TABLE praise_award_types MODIFY scoring_mode ENUM('scored', 'eligibility_only', 'classification') NOT NULL DEFAULT 'scored'");

        Schema::table('praise_award_types', function (Blueprint $table) {
            $table->json('rater_composition')->nullable()->after('min_evaluators');
            $table->json('classification_rule')->nullable()->after('rater_composition');
        });

        Schema::table('praise_nominations', function (Blueprint $table) {
            $table->json('extra_fields')->nullable()->after('qualification_snapshot');
        });

        Schema::table('praise_criterion_scores', function (Blueprint $table) {
            $table->string('rater_source')->nullable()->after('score');
        });
    }

    public function down(): void
    {
        Schema::table('praise_criterion_scores', function (Blueprint $table) {
            $table->dropColumn('rater_source');
        });

        Schema::table('praise_nominations', function (Blueprint $table) {
            $table->dropColumn('extra_fields');
        });

        Schema::table('praise_award_types', function (Blueprint $table) {
            $table->dropColumn(['rater_composition', 'classification_rule']);
        });

        DB::statement("ALTER TABLE praise_award_types MODIFY scoring_mode ENUM('scored', 'eligibility_only') NOT NULL DEFAULT 'scored'");

        Schema::table('praise_committee_members', function (Blueprint $table) {
            $table->dropForeign(['award_type_id']);
            $table->dropColumn(['award_type_id', 'specialist_role']);
        });
    }
};

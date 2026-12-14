<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A period can now have two reviews: the advance computation and the actual one. Existing rows
 * become 'actual', and code already running (which never sets basis) keeps writing actual rows.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hazard_period_reviews', function (Blueprint $table) {
            $table->string('basis', 10)->default('actual')->after('period_to');
            $table->date('cut_off_date')->nullable()->after('basis');
            // Add the wider unique key before dropping the narrower one.
            $table->unique(['period_from', 'period_to', 'basis'], 'hazard_reviews_period_basis_unique');
            $table->dropUnique('hazard_reviews_period_unique');
        });
    }

    public function down(): void
    {
        Schema::table('hazard_period_reviews', function (Blueprint $table) {
            $table->unique(['period_from', 'period_to'], 'hazard_reviews_period_unique');
            $table->dropUnique('hazard_reviews_period_basis_unique');
            $table->dropColumn(['basis', 'cut_off_date']);
        });
    }
};

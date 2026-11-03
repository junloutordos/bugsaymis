<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Links a calendar entry to the HR work suspension it was recorded from, so the entry is
 * kept in step with it (and removed with it) and can't be deleted by hand.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('school_calendar_events', function (Blueprint $table) {
            $table->foreignId('holiday_id')->nullable()->unique()->after('title')
                ->constrained('holidays')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('school_calendar_events', function (Blueprint $table) {
            $table->dropConstrainedForeignId('holiday_id');
        });
    }
};

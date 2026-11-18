<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Traces a homeroom activity log back to the AMS activity (Special Order) it was prefilled from, so the same
     * event is not logged twice for a section and day. Plain indexed nullable column, no FK: additive only, and
     * an AMS activity may be removed without touching attendance history.
     */
    public function up(): void
    {
        Schema::table('homeroom_activity_logs', function (Blueprint $table) {
            $table->unsignedBigInteger('ams_activity_id')->nullable()->after('is_off_campus');
            $table->index('ams_activity_id');
        });
    }

    public function down(): void
    {
        Schema::table('homeroom_activity_logs', function (Blueprint $table) {
            $table->dropIndex(['ams_activity_id']);
            $table->dropColumn('ams_activity_id');
        });
    }
};

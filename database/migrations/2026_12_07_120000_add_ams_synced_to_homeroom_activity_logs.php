<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** SWR-2026-0045: marks a Homeroom activity log that was written from AMS attendance (until an adviser edits it). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('homeroom_activity_logs', function (Blueprint $table) {
            $table->boolean('ams_synced')->default(false)->after('ams_activity_id');
        });
    }

    public function down(): void
    {
        Schema::table('homeroom_activity_logs', function (Blueprint $table) {
            $table->dropColumn('ams_synced');
        });
    }
};

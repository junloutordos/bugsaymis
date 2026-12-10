<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // SWR-2026-0079: LeAP Advising attendance is stored as an activity, marked so it can be told apart.
        Schema::table('homeroom_activity_logs', function (Blueprint $table) {
            $table->boolean('is_leap')->default(false)->after('is_off_campus');
        });
    }

    public function down(): void
    {
        Schema::table('homeroom_activity_logs', function (Blueprint $table) {
            $table->dropColumn('is_leap');
        });
    }
};

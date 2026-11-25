<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** QMS 4.10 steps 5-6: HR checks the time of departure and return, then files the copy. Additive (nullable). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gatepass', function (Blueprint $table) {
            $table->unsignedBigInteger('hr_checked_by')->nullable()->after('time_consumed');
            $table->timestamp('hr_checked_at')->nullable()->after('hr_checked_by');
        });
    }

    public function down(): void
    {
        Schema::table('gatepass', function (Blueprint $table) {
            $table->dropColumn(['hr_checked_by', 'hr_checked_at']);
        });
    }
};

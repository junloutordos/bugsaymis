<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** HR can settle a pass whose slip will never come back: 'not_used' or 'waived'. Additive (nullable). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gatepass', function (Blueprint $table) {
            $table->string('return_resolution', 20)->nullable()->after('hr_checked_at');
            $table->string('return_resolution_reason', 500)->nullable()->after('return_resolution');
            $table->unsignedBigInteger('return_resolved_by')->nullable()->after('return_resolution_reason');
            $table->timestamp('return_resolved_at')->nullable()->after('return_resolved_by');
        });
    }

    public function down(): void
    {
        Schema::table('gatepass', function (Blueprint $table) {
            $table->dropColumn(['return_resolution', 'return_resolution_reason', 'return_resolved_by', 'return_resolved_at']);
        });
    }
};

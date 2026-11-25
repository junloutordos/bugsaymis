<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * QMS 4.10: a Unit Head checks and signs the gate pass before the Division Chief approves.
 * Additive only (nullable columns), so the old code keeps working while both versions run side by side.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gatepass', function (Blueprint $table) {
            $table->unsignedBigInteger('unit_head_id')->nullable()->after('status');
            $table->timestamp('unit_head_acted_at')->nullable()->after('unit_head_id');
        });
    }

    public function down(): void
    {
        Schema::table('gatepass', function (Blueprint $table) {
            $table->dropColumn(['unit_head_id', 'unit_head_acted_at']);
        });
    }
};

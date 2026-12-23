<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ict_pms_equipment', function (Blueprint $table) {
            $table->timestamp('removed_at')->nullable()->after('equipment_id');
            $table->foreignId('removed_by')->nullable()->after('removed_at')->constrained('users')->nullOnDelete();
            $table->string('removal_reason', 40)->nullable()->after('removed_by');
            $table->text('removal_remarks')->nullable()->after('removal_reason');
        });

        Schema::table('ict_pms_history', function (Blueprint $table) {
            $table->date('scheduled_date')->nullable()->after('pms_date');
            $table->string('reason', 40)->nullable()->after('type');
        });
    }

    public function down(): void
    {
        Schema::table('ict_pms_equipment', function (Blueprint $table) {
            $table->dropConstrainedForeignId('removed_by');
            $table->dropColumn(['removed_at', 'removal_reason', 'removal_remarks']);
        });

        Schema::table('ict_pms_history', function (Blueprint $table) {
            $table->dropColumn(['scheduled_date', 'reason']);
        });
    }
};

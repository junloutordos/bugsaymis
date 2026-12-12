<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SWR-2026-0086 / 0087: the Activity Proposal (PSHS-00-F-DSA-01) and the Activity Report (PSHS-00-F-DSA-06) are stored as
 * alp_reports rows of their own types, tied to one activity. Additive only: both columns are nullable.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('alp_reports', function (Blueprint $table) {
            $table->unsignedBigInteger('alp_activity_id')->nullable()->after('alp_program_cycle_id');
            $table->string('form_no', 40)->nullable()->after('period');
            $table->index(['alp_activity_id', 'report_type'], 'alp_reports_activity_type_index');
            $table->index('form_no', 'alp_reports_form_no_index');
            $table->foreign('alp_activity_id', 'alp_reports_activity_fk')->references('id')->on('alp_activities')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('alp_reports', function (Blueprint $table) {
            $table->dropForeign('alp_reports_activity_fk');
            $table->dropIndex('alp_reports_activity_type_index');
            $table->dropIndex('alp_reports_form_no_index');
            $table->dropColumn(['alp_activity_id', 'form_no']);
        });
    }
};

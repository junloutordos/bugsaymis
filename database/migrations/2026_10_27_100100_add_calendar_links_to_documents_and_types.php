<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Additive hooks for the Calendar of Activities: a document type can require
     * a calendar-validated proposal, a document remembers the activity/proposal it
     * was logged for, and a competition can point at its calendar entry (budget).
     */
    public function up(): void
    {
        Schema::table('document_types', function (Blueprint $table) {
            $table->boolean('requires_calendar')->default(false)->after('applicable_to');
        });

        Schema::table('documents', function (Blueprint $table) {
            $table->foreignId('calendar_activity_id')->nullable()->after('overall_status')
                ->constrained('calendar_activities')->nullOnDelete();
            $table->foreignId('calendar_proposal_id')->nullable()->after('calendar_activity_id')
                ->constrained('calendar_proposals')->nullOnDelete();
        });

        Schema::table('competitions', function (Blueprint $table) {
            $table->foreignId('calendar_activity_id')->nullable()->after('it_job_request_id')
                ->constrained('calendar_activities')->nullOnDelete();
        });

        // The existing Activity Proposal type (if the office already created one) starts requiring the calendar.
        DB::table('document_types')
            ->where(fn ($q) => $q->where('name', 'like', '%Activity Proposal%')->orWhere('code', 'APR'))
            ->update(['requires_calendar' => true]);
    }

    public function down(): void
    {
        Schema::table('competitions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('calendar_activity_id');
        });
        Schema::table('documents', function (Blueprint $table) {
            $table->dropConstrainedForeignId('calendar_proposal_id');
            $table->dropConstrainedForeignId('calendar_activity_id');
        });
        Schema::table('document_types', function (Blueprint $table) {
            $table->dropColumn('requires_calendar');
        });
    }
};

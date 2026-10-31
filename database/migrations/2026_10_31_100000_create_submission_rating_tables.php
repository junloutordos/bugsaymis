<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SWR-2026-0009 — Submission Rating Report. Additive only (new tables).
 *
 *   document types  → what unit members submit (TOS/Answer Key/TQ, SIM, ...) + editable Q/E/T rubric text
 *   reports         → one sheet per academic unit, school year, quarter and document type
 *   entries         → one row per submission (a member can have several), rated Q/E/T on a 1-5 scale
 *   ipcr tags       → which IPCR V2 target a submission is evidence for
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('submission_rating_document_types', function (Blueprint $table) {
            $table->id();
            $table->string('code', 40)->unique();
            $table->string('name', 160);
            $table->boolean('requires_subject')->default(false);
            $table->text('rubric_quality')->nullable();
            $table->text('rubric_efficiency')->nullable();
            $table->text('rubric_timeliness')->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('submission_rating_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_year_id')->constrained('school_years')->cascadeOnDelete();
            $table->foreignId('academic_unit_id')->constrained('academic_units')->cascadeOnDelete();
            $table->foreignId('document_type_id')->constrained('submission_rating_document_types')->cascadeOnDelete();
            $table->unsignedTinyInteger('quarter');
            // draft → awaiting_acidaa → awaiting_cid → acknowledged (returned reports go back to draft)
            $table->string('status', 30)->default('draft');
            $table->unsignedSmallInteger('cycle')->default(1);
            $table->json('snapshot')->nullable();
            $table->text('missing_acknowledged')->nullable();

            $table->foreignId('prepared_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('prepared_at')->nullable();
            $table->foreignId('acidaa_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('acidaa_at')->nullable();
            $table->foreignId('cid_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cid_at')->nullable();
            $table->string('acting_as', 20)->nullable();

            $table->foreignId('returned_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('returned_at')->nullable();
            $table->text('returned_reason')->nullable();
            $table->timestamps();

            $table->unique(['school_year_id', 'academic_unit_id', 'document_type_id', 'quarter'], 'sr_reports_unique');
            $table->index('status', 'sr_reports_status_idx');
        });

        Schema::create('submission_rating_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('report_id')->constrained('submission_rating_reports')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('subject_id')->nullable()->constrained('subjects')->nullOnDelete();
            $table->string('subject_label', 120)->nullable();
            $table->string('position_snapshot', 160)->nullable();
            $table->dateTime('submitted_at');
            $table->string('submitted_via', 10)->default('head'); // head | member
            $table->foreignId('logged_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('document_name', 200)->nullable();
            $table->string('document_link', 500)->nullable();
            $table->string('document_s3_key', 300)->nullable();

            $table->unsignedTinyInteger('quality')->nullable();
            $table->unsignedTinyInteger('efficiency')->nullable();
            $table->unsignedTinyInteger('timeliness')->nullable();
            $table->text('remarks')->nullable();
            $table->foreignId('rated_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('rated_at')->nullable();
            $table->timestamps();

            $table->index(['report_id', 'user_id'], 'sr_entries_report_user_idx');
            $table->index(['user_id', 'submitted_at'], 'sr_entries_user_date_idx');
        });

        Schema::create('submission_rating_ipcr_tags', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entry_id')->constrained('submission_rating_entries')->cascadeOnDelete();
            $table->foreignId('ipcr_v2_id')->constrained('ipcr_v2_records')->cascadeOnDelete();
            $table->string('item_type', 10); // core | support
            $table->unsignedBigInteger('item_id');
            $table->foreignId('tagged_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['entry_id', 'item_type', 'item_id'], 'sr_tags_unique');
            $table->index(['ipcr_v2_id', 'item_type', 'item_id'], 'sr_tags_item_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('submission_rating_ipcr_tags');
        Schema::dropIfExists('submission_rating_entries');
        Schema::dropIfExists('submission_rating_reports');
        Schema::dropIfExists('submission_rating_document_types');
    }
};

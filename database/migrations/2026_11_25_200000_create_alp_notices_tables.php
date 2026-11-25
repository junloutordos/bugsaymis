<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ALP Notices (SWR-2026-0060): memos, class suspensions and advisories posted by the ALP Coordinator, read by the
 * members of the clubs they are addressed to. New tables only, so the running code is untouched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('alp_notices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_year_id')->constrained('school_years');
            $table->string('category', 30);
            $table->string('title');
            $table->longText('body')->nullable();
            $table->string('memo_no', 80)->nullable();
            $table->string('issued_by')->nullable();
            $table->date('date_issued');
            $table->date('effective_from')->nullable();
            $table->date('effective_to')->nullable();
            $table->string('audience', 10)->default('selected'); // all | selected (all = every open club at posting time)
            $table->string('status', 12)->default('published'); // published | archived
            $table->timestamp('published_at')->nullable();
            $table->boolean('record_only')->default(false);      // historical memo: nothing is sent to members
            $table->timestamp('notified_at')->nullable();        // set once when members were pushed/emailed
            $table->foreignId('created_by')->constrained('users');
            $table->timestamp('archived_at')->nullable();
            $table->unsignedBigInteger('archived_by')->nullable();
            $table->string('archive_reason', 500)->nullable();
            $table->timestamps();

            $table->index(['school_year_id', 'status']);
            $table->index(['effective_from', 'effective_to']);
        });

        Schema::create('alp_notice_cycles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('alp_notice_id')->constrained('alp_notices')->cascadeOnDelete();
            $table->foreignId('alp_program_cycle_id')->constrained('alp_program_cycles')->cascadeOnDelete();
            $table->unique(['alp_notice_id', 'alp_program_cycle_id']);
        });

        Schema::create('alp_notice_files', function (Blueprint $table) {
            $table->id();
            $table->foreignId('alp_notice_id')->constrained('alp_notices')->cascadeOnDelete();
            $table->string('file_id', 500);
            $table->string('original_name');
            $table->string('mime', 100);
            $table->unsignedInteger('size');
            $table->unsignedBigInteger('uploaded_by')->nullable();
            $table->timestamps();
        });

        Schema::create('alp_notice_reads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('alp_notice_id')->constrained('alp_notices')->cascadeOnDelete();
            $table->unsignedBigInteger('student_id');
            $table->timestamp('read_at');
            $table->unique(['alp_notice_id', 'student_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('alp_notice_reads');
        Schema::dropIfExists('alp_notice_files');
        Schema::dropIfExists('alp_notice_cycles');
        Schema::dropIfExists('alp_notices');
    }
};

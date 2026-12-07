<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ILA Monitoring Report submission and signing (SWR-2026-0073) — one per class record per quarter:
 * Subject Teacher submits and signs → Homeroom Coordinator → ACIDAA → CID Chief.
 * Additive only: a new table, nothing the running code reads is changed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ila_monitoring_reports', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('class_record_id');
            $table->unsignedTinyInteger('quarter');
            $table->string('status', 32)->default('draft');
            $table->unsignedSmallInteger('cycle')->default(1);

            // The report the signers sign, frozen when the teacher submits.
            $table->json('snapshot')->nullable();

            // The designated approvers, resolved when the teacher submits.
            $table->unsignedBigInteger('coordinator_user_id')->nullable();
            $table->unsignedBigInteger('acidaa_user_id')->nullable();

            $table->unsignedBigInteger('prepared_by_id')->nullable();
            $table->timestamp('prepared_at')->nullable();
            $table->unsignedBigInteger('coordinator_by_id')->nullable();
            $table->timestamp('coordinator_at')->nullable();
            $table->unsignedBigInteger('acidaa_by_id')->nullable();
            $table->timestamp('acidaa_at')->nullable();
            $table->unsignedBigInteger('cid_by_id')->nullable();
            $table->timestamp('cid_at')->nullable();
            $table->string('acting_as', 20)->nullable();

            $table->unsignedBigInteger('returned_by_id')->nullable();
            $table->timestamp('returned_at')->nullable();
            $table->text('returned_reason')->nullable();
            $table->timestamps();

            $table->unique(['class_record_id', 'quarter'], 'ila_report_record_q_unique');
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ila_monitoring_reports');
    }
};

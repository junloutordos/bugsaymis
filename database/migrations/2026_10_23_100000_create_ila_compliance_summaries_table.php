<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Summary of Independent Learning Activity Compliance — one per section per quarter,
 * prepared by the ACIDAA, noted by the CID Chief, then by the Campus Director (SWR-2026-0026).
 * Additive only: new table, nothing the running code reads is changed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ila_compliance_summaries', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('school_year_id');
            $table->unsignedBigInteger('section_id');
            $table->unsignedTinyInteger('quarter');
            $table->string('status', 32)->default('draft');
            $table->unsignedSmallInteger('cycle')->default(1);

            // The numbers the approvers sign, frozen when the ACIDAA submits.
            $table->json('snapshot')->nullable();

            $table->unsignedBigInteger('prepared_by_id')->nullable();
            $table->timestamp('prepared_at')->nullable();
            $table->unsignedBigInteger('cid_by_id')->nullable();
            $table->timestamp('cid_at')->nullable();
            $table->unsignedBigInteger('director_by_id')->nullable();
            $table->timestamp('director_at')->nullable();
            $table->string('acting_as', 20)->nullable();

            $table->unsignedBigInteger('returned_by_id')->nullable();
            $table->timestamp('returned_at')->nullable();
            $table->text('returned_reason')->nullable();
            $table->timestamps();

            $table->unique(['school_year_id', 'section_id', 'quarter'], 'ila_summary_sy_section_q_unique');
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ila_compliance_summaries');
    }
};

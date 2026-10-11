<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SWR-2026-0006 — subject teachers enter the CIM 4.6 Character Rating (7 traits, E / VG / NI)
 * per class record per quarter. One ratings row per rater per student; one submission row per
 * rater per record-quarter (draft | complete). Additive only — safe for blue-green deploys.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('class_record_character_ratings', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('class_record_quarter_id');
            $table->unsignedBigInteger('class_record_student_id');
            $table->unsignedBigInteger('rater_id');                 // users.id of the subject teacher
            foreach (['a', 'b', 'c', 'd', 'e', 'f', 'g'] as $t) {
                $table->string("trait_{$t}", 2)->nullable();         // E | VG | NI
            }
            $table->timestamps();

            $table->foreign('class_record_quarter_id', 'crcr_quarter_fk')
                ->references('id')->on('class_record_quarters')->cascadeOnDelete();
            $table->foreign('class_record_student_id', 'crcr_student_fk')
                ->references('id')->on('class_record_students')->cascadeOnDelete();
            $table->unique(['class_record_quarter_id', 'class_record_student_id', 'rater_id'], 'crcr_unique');
            $table->index('rater_id', 'crcr_rater_idx');
        });

        Schema::create('class_record_character_submissions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('class_record_quarter_id');
            $table->unsignedBigInteger('rater_id');
            $table->string('status', 10)->default('draft');         // draft | complete
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('reopened_at')->nullable();
            $table->timestamp('reminded_at')->nullable();
            $table->timestamps();

            $table->foreign('class_record_quarter_id', 'crcs_quarter_fk')
                ->references('id')->on('class_record_quarters')->cascadeOnDelete();
            $table->unique(['class_record_quarter_id', 'rater_id'], 'crcs_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('class_record_character_submissions');
        Schema::dropIfExists('class_record_character_ratings');
    }
};

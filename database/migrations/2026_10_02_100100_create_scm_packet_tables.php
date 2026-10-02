<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('scm_packets', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('section_id')->index();
            $table->unsignedBigInteger('school_year_id')->index();
            $table->unsignedTinyInteger('quarter');
            $table->string('status', 20)->default('draft')->index();
            $table->longText('snapshot')->nullable();
            $table->timestamp('snapshot_at')->nullable();
            $table->unsignedBigInteger('submitted_by')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->unsignedBigInteger('checked_by')->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->unsignedBigInteger('locked_by')->nullable();
            $table->timestamp('locked_at')->nullable();
            $table->timestamps();
            $table->unique(['section_id', 'school_year_id', 'quarter'], 'scm_packets_section_sy_q_unique');
        });

        Schema::create('scm_character_ratings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('packet_id')->constrained('scm_packets')->cascadeOnDelete();
            $table->unsignedInteger('student_id');           // legacy INT pk; no FK
            $table->char('trait', 1);                        // A..G
            $table->unsignedTinyInteger('indicator');        // 1..7
            $table->string('rating', 2);                     // E | VG | NI
            $table->timestamps();
            $table->unique(['packet_id', 'student_id', 'trait', 'indicator'], 'scm_char_rating_unique');
        });

        Schema::create('scm_narratives', function (Blueprint $table) {
            $table->id();
            $table->foreignId('packet_id')->constrained('scm_packets')->cascadeOnDelete();
            $table->unsignedInteger('student_id');
            $table->string('kind', 20);                      // low_grade | anecdotal | smct_gwa
            $table->string('subject_key', 80)->default('');  // '' when not subject-specific
            $table->json('fields');
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->unique(['packet_id', 'student_id', 'kind', 'subject_key'], 'scm_narrative_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scm_narratives');
        Schema::dropIfExists('scm_character_ratings');
        Schema::dropIfExists('scm_packets');
    }
};

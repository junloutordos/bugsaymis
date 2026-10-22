<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('scm_character_cell_overrides')) {
            return;
        }

        Schema::create('scm_character_cell_overrides', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('school_year_id');
            $table->unsignedTinyInteger('quarter');
            $table->unsignedInteger('student_id');           // legacy INT pk; no FK
            $table->string('trait', 1);                      // A–G
            $table->unsignedBigInteger('class_record_quarter_id'); // the teacher's column: record quarter + rater
            $table->unsignedBigInteger('rater_id');
            $table->string('rating', 2);                     // E | VG | NI — the adviser's value for that teacher's cell
            $table->string('reason', 500);
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->unique(['school_year_id', 'quarter', 'student_id', 'trait', 'class_record_quarter_id', 'rater_id'], 'scm_char_cell_ovr_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scm_character_cell_overrides');
    }
};

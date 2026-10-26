<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('scm_character_trait_overrides')) {
            return;
        }

        Schema::create('scm_character_trait_overrides', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('school_year_id');
            $table->unsignedTinyInteger('quarter');
            $table->unsignedInteger('student_id');           // legacy INT pk; no FK
            $table->string('trait', 1);                      // A–G
            $table->string('rating', 2);                     // E | VG | NI — the adviser's Mode for the trait
            $table->string('reason', 500);
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->unique(['school_year_id', 'quarter', 'student_id', 'trait'], 'scm_char_trait_ovr_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scm_character_trait_overrides');
    }
};

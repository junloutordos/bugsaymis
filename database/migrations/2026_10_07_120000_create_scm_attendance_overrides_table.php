<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('scm_attendance_overrides', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('section_id');
            $table->unsignedBigInteger('school_year_id');
            $table->unsignedInteger('student_id');           // legacy INT pk; no FK
            $table->char('month', 7);                        // YYYY-MM
            $table->string('category', 3);                   // ET|UT|ECC|UCC|EA|UA
            $table->unsignedTinyInteger('value');
            $table->string('reason', 500);
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->unique(['section_id', 'school_year_id', 'student_id', 'month', 'category'], 'scm_att_ovr_unique');
            $table->index(['section_id', 'school_year_id'], 'scm_att_ovr_section');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scm_attendance_overrides');
    }
};

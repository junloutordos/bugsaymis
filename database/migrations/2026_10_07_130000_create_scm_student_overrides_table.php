<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('scm_student_overrides', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('school_year_id');
            $table->unsignedInteger('student_id');           // legacy INT pk; no FK
            $table->string('field', 20);                     // scholar
            $table->string('value', 20);                     // City | Regional | None
            $table->string('reason', 500);
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->unique(['school_year_id', 'student_id', 'field'], 'scm_student_ovr_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scm_student_overrides');
    }
};

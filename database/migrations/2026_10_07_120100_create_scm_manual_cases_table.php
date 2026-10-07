<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('scm_manual_cases', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('section_id');
            $table->unsignedBigInteger('school_year_id');
            $table->unsignedInteger('student_id');
            $table->date('incident_date');
            $table->string('offense', 255);
            $table->string('status', 20)->default('filed');  // filed|received|under_review|resolved
            $table->string('action_taken', 1000)->nullable();
            $table->string('reason', 500);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->index(['section_id', 'school_year_id', 'incident_date'], 'scm_manual_cases_lookup');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scm_manual_cases');
    }
};

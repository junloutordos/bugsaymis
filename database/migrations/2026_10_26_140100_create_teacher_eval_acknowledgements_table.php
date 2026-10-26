<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('teacher_eval_acknowledgements')) {
            return;
        }

        // Records only that a student read and agreed to the briefing for a period.
        // Deliberately holds nothing about their answers, so it cannot link a student to a response.
        Schema::create('teacher_eval_acknowledgements', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('period_id');
            $table->unsignedBigInteger('student_id');
            $table->timestamp('accepted_at');
            $table->timestamps();

            $table->unique(['period_id', 'student_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('teacher_eval_acknowledgements');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A late-evaluation window for ONE student in a finalized period: the student can still finish their pending
     * evaluations until expires_at while the period stays finalized for everyone else. Additive (new table only).
     */
    public function up(): void
    {
        Schema::create('teacher_eval_late_grants', function (Blueprint $t) {
            $t->id();
            $t->foreignId('period_id')->constrained('teacher_eval_periods')->cascadeOnDelete();
            $t->integer('student_id')->comment('FK to students.id (legacy INT pk); no constraint');
            $t->foreignId('granted_by')->constrained('users')->cascadeOnDelete();
            $t->string('reason');
            $t->timestamp('expires_at');
            $t->timestamp('revoked_at')->nullable();
            $t->foreignId('revoked_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();

            $t->index(['period_id', 'student_id'], 'te_late_period_student_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('teacher_eval_late_grants');
    }
};

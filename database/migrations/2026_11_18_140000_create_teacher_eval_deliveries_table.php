<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One row per release notice (teacher or unit head) per release version, so CID can see who was emailed
     * and resend a failure. Additive (new table only).
     */
    public function up(): void
    {
        Schema::create('teacher_eval_deliveries', function (Blueprint $t) {
            $t->id();
            $t->foreignId('period_id')->constrained('teacher_eval_periods')->cascadeOnDelete();
            $t->foreignId('recipient_id')->constrained('users')->cascadeOnDelete();
            $t->string('kind', 16);
            $t->unsignedInteger('version');
            $t->string('email_status', 16);
            $t->text('error')->nullable();
            $t->timestamp('sent_at')->nullable();
            $t->timestamps();

            $t->unique(['period_id', 'recipient_id', 'kind', 'version'], 'te_deliveries_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('teacher_eval_deliveries');
    }
};

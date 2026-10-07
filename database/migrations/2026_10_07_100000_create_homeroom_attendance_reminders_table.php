<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('homeroom_attendance_reminders')) {
            return;
        }

        Schema::create('homeroom_attendance_reminders', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('section_id')->comment('FK to sections.id (legacy INT pk); no constraint');
            $table->foreignId('teacher_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('sent_by')->constrained('users')->cascadeOnDelete();
            $table->json('subjects')->comment('[{subject, dates:[Y-m-d]}] the reminder listed');
            $table->timestamp('sent_at');
            $table->timestamps();

            // One reminder per teacher per section per day is enforced in code;
            // this index serves that lookup and the "last reminded" labels.
            $table->index(['section_id', 'teacher_id', 'sent_at'], 'hmrm_reminder_lookup_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('homeroom_attendance_reminders');
    }
};

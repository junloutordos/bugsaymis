<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('homeroom_attendance_reminders', function (Blueprint $table) {
            // Automatic reminders have no human sender.
            $table->unsignedBigInteger('sent_by')->nullable()->change();
            $table->string('source', 12)->default('manual')->after('sent_by');   // manual|auto|escalation
            $table->string('channels', 40)->nullable()->after('source');         // e.g. "bell,push,email"
        });

        Schema::create('homeroom_attendance_compliance_waivers', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('section_id')->comment('FK to sections.id (legacy INT pk); no constraint');
            $table->unsignedBigInteger('teacher_id');
            $table->unsignedInteger('subject_id')->nullable()->comment('null = every class of this teacher on that date');
            $table->date('date');
            $table->string('reason', 500);
            $table->unsignedBigInteger('created_by');
            $table->timestamps();

            $table->index(['section_id', 'date'], 'hmcw_section_date_idx');
            $table->index('teacher_id', 'hmcw_teacher_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('homeroom_attendance_compliance_waivers');

        Schema::table('homeroom_attendance_reminders', function (Blueprint $table) {
            $table->dropColumn(['source', 'channels']);
        });
    }
};

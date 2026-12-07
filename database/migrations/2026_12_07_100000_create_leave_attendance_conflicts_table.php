<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('leave_attendance_conflicts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('leave_application_id')->constrained('leave_applications')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->date('work_date');
            // The DTR times found on the day, e.g. {"time_in_am":"07:58:00","time_out_pm":"17:02:00"}.
            $table->json('punches');
            // open → HR still has to look; cancelled → HR dropped the date from the leave;
            // dismissed → HR said the leave stands; cleared → the conflict went away by itself
            // (leave cancelled another way, punches removed).
            $table->enum('status', ['open', 'cancelled', 'dismissed', 'cleared'])->default('open')->index();
            $table->timestamp('detected_at')->useCurrent();
            $table->timestamp('notified_at')->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->string('remarks', 500)->nullable();
            $table->timestamps();

            $table->unique(['leave_application_id', 'work_date'], 'lac_leave_date_unique');
            $table->index(['user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('leave_attendance_conflicts');
    }
};

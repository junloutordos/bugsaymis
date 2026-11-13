<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dtr_submission_settings', function (Blueprint $table) {
            $table->id();
            $table->string('group', 20)->unique();                       // plantilla | non_plantilla
            $table->unsignedTinyInteger('due_days_after_period_end')->default(5);
            $table->unsignedTinyInteger('expected_cycle_days')->default(15);
            $table->unsignedTinyInteger('auto_lock_working_days')->default(7);
            $table->date('required_from')->default('2026-11-01');
            $table->timestamps();
        });

        $now = now();
        foreach (['plantilla', 'non_plantilla'] as $group) {
            DB::table('dtr_submission_settings')->insert([
                'group' => $group, 'due_days_after_period_end' => 5, 'expected_cycle_days' => 15,
                'auto_lock_working_days' => 7, 'required_from' => '2026-11-01',
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        Schema::create('dtr_submissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('group', 20);
            $table->date('date_from');
            $table->date('date_to');
            $table->string('status', 20)->default('open');               // open | submitted | approved | returned
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('locked_at')->nullable();
            $table->foreignId('locked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('lock_source', 10)->nullable();               // manual | auto
            $table->string('lock_reason', 255)->nullable();
            $table->timestamp('unlocked_at')->nullable();
            $table->foreignId('unlocked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('unlock_reason', 255)->nullable();
            $table->unsignedSmallInteger('late_days')->default(0);
            $table->json('totals')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'date_from', 'date_to']);
            $table->index(['user_id', 'date_to']);
        });

        Schema::create('dtr_submission_reminders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();      // the employee
            $table->foreignId('recipient_id')->constrained('users')->cascadeOnDelete();
            $table->date('period_end');
            $table->string('stage', 40);
            $table->timestamp('sent_at');

            $table->unique(['user_id', 'recipient_id', 'period_end', 'stage'], 'dtr_sub_reminders_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dtr_submission_reminders');
        Schema::dropIfExists('dtr_submissions');
        Schema::dropIfExists('dtr_submission_settings');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A Registrar can close a pending Class Admission Slip item WITHOUT issuing a slip
     * (e.g. Quarter 1 slips that were issued manually on paper). One row per closed item;
     * the source attendance rows are stamped with this id (see the next migration).
     * Additive only — safe for blue/green deploys.
     */
    public function up(): void
    {
        Schema::create('admission_slip_closures', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('student_id');
            $table->unsignedInteger('section_id');
            $table->unsignedBigInteger('school_year_id')->nullable();
            $table->date('infraction_date');
            $table->string('infraction_type', 40);
            $table->enum('excused_status', ['excused', 'unexcused']);
            $table->string('reason_code', 30);
            $table->string('reason_other', 255)->nullable();
            $table->string('remarks', 255)->nullable();
            $table->string('batch', 40)->nullable();
            $table->foreignId('closed_by')->constrained('users')->cascadeOnDelete();
            $table->timestamp('closed_at');
            $table->foreignId('reopened_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reopened_at')->nullable();
            $table->timestamps();

            $table->index(['student_id', 'infraction_date'], 'slip_closure_student_date_idx');
            $table->index(['section_id', 'infraction_date'], 'slip_closure_section_date_idx');
            $table->index('batch', 'slip_closure_batch_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admission_slip_closures');
    }
};

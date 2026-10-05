<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('admission_slip_requests')) {
            return;
        }

        Schema::create('admission_slip_requests', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('student_id');
            $table->unsignedBigInteger('section_id');
            $table->unsignedBigInteger('school_year_id');
            $table->json('items');
            $table->string('reason', 255);
            $table->enum('attachment_type', ['medical_certificate', 'parent_letter'])->nullable();
            $table->string('supporting_document_path')->nullable();
            $table->enum('status', ['pending', 'approved', 'rejected', 'cancelled'])->default('pending');
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('decision_note', 255)->nullable();
            $table->json('admission_slip_ids')->nullable();
            $table->timestamps();

            $table->index(['student_id', 'status']);
            $table->index(['section_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admission_slip_requests');
    }
};

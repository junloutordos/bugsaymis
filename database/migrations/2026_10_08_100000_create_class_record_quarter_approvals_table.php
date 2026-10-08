<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('class_record_quarter_approvals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('class_record_id')->constrained('class_records', 'id', 'crqa_record_fk')->cascadeOnDelete();
            $table->foreignId('class_record_quarter_id')->constrained('class_record_quarters', 'id', 'crqa_quarter_fk')->cascadeOnDelete();
            $table->unsignedTinyInteger('quarter');
            $table->string('type', 16);                       // submission | unlock
            $table->unsignedSmallInteger('cycle');
            $table->string('status', 24);                     // awaiting_auh|awaiting_acidaa|awaiting_cid|approved|returned|cancelled
            $table->foreignId('requested_by_id')->nullable()->constrained('users', 'id', 'crqa_requester_fk')->nullOnDelete();
            $table->timestamp('requested_at')->nullable();
            $table->text('reason')->nullable();               // unlock reason / return reason
            $table->unsignedBigInteger('auh_user_id')->nullable();     // snapshotted approvers
            $table->unsignedBigInteger('acidaa_user_id')->nullable();
            $table->unsignedBigInteger('auh_by_id')->nullable();
            $table->timestamp('auh_at')->nullable();
            $table->unsignedBigInteger('acidaa_by_id')->nullable();
            $table->timestamp('acidaa_at')->nullable();
            $table->unsignedBigInteger('cid_by_id')->nullable();
            $table->timestamp('cid_at')->nullable();
            $table->json('cascade_quarters')->nullable();
            $table->char('content_hash', 64)->nullable();
            $table->string('acting_as', 16)->nullable();      // admin
            $table->timestamp('last_reminded_at')->nullable();
            $table->unsignedSmallInteger('reminder_count')->default(0);
            $table->boolean('legacy_record_signoff')->default(false);
            $table->timestamps();

            $table->unique(['class_record_id', 'quarter', 'type', 'cycle'], 'crqa_cycle_unique');
            $table->index('status', 'crqa_status_idx');
            $table->index(['auh_user_id', 'status'], 'crqa_auh_idx');
            $table->index(['acidaa_user_id', 'status'], 'crqa_acidaa_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('class_record_quarter_approvals');
    }
};

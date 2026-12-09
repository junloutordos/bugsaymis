<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('delegation_requests', function (Blueprint $table) {
            $table->id();
            $table->string('request_no', 20)->unique();

            $table->foreignId('delegator_id')->constrained('users')->cascadeOnDelete()->comment('The approver whose authority is delegated');
            $table->foreignId('delegate_id')->constrained('users')->cascadeOnDelete()->comment('Who will act, as themselves, under the Special Order');
            $table->foreignId('filed_by')->constrained('users')->cascadeOnDelete()->comment('The approver, or their secretary / HR');

            $table->date('starts_on');
            $table->date('ends_on');
            $table->text('reason')->nullable();
            $table->boolean('pause_delegator')->default(false)->comment('Suspend the approver\'s own approvals during the period');

            // Special Order evidence: a released Issuance, or an uploaded scan
            $table->string('so_source', 20)->comment('issuance | upload');
            $table->unsignedBigInteger('so_issuance_id')->nullable();
            $table->string('so_number', 100)->nullable();
            $table->date('so_date')->nullable();
            $table->string('so_title', 255)->nullable();
            $table->string('so_file_path', 500)->nullable();
            $table->string('so_file_name', 255)->nullable();
            $table->string('so_file_mime', 100)->nullable();
            $table->unsignedInteger('so_file_size')->nullable();

            $table->string('status', 30)->default('pending_acceptance');
            $table->timestamp('delegate_responded_at')->nullable();
            $table->text('delegate_response_note')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->text('decision_note')->nullable();
            $table->unsignedBigInteger('delegation_id')->nullable()->comment('access_delegations row created on approval');

            $table->timestamps();

            $table->index(['status', 'ends_on'], 'idx_delegation_requests_status_end');
            $table->index(['delegator_id', 'status'], 'idx_delegation_requests_delegator');
            $table->index(['delegate_id', 'status'], 'idx_delegation_requests_delegate');
        });

        Schema::create('delegation_request_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('request_id')->constrained('delegation_requests')->cascadeOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('event', 40);
            $table->text('note')->nullable();
            $table->json('meta')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['request_id', 'id'], 'idx_delegation_events_request');
        });

        Schema::create('delegation_actions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('delegation_id');
            $table->foreignId('delegate_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('delegator_id')->constrained('users')->cascadeOnDelete();
            $table->string('action', 60);
            $table->string('subject_type', 150)->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->string('subject_label', 255)->nullable();
            $table->string('stage', 60)->nullable();
            $table->timestamp('occurred_at')->useCurrent();

            $table->index(['delegation_id', 'occurred_at'], 'idx_delegation_actions_delegation');
            $table->index(['delegate_id', 'occurred_at'], 'idx_delegation_actions_delegate');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('delegation_actions');
        Schema::dropIfExists('delegation_request_events');
        Schema::dropIfExists('delegation_requests');
    }
};

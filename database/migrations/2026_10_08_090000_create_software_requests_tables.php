<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('software_requests')) {
            Schema::create('software_requests', function (Blueprint $table) {
                $table->id();
                $table->string('request_no', 20)->unique();
                $table->unsignedBigInteger('user_id');
                $table->string('type', 20);
                $table->string('title', 200);
                $table->text('description');
                $table->string('module_key', 100)->nullable();
                $table->text('justification')->nullable();
                $table->string('urgency', 10)->default('normal');
                $table->text('affected_roles')->nullable();
                $table->string('status', 20)->default('submitted');
                $table->string('triage_status', 10)->default('pending');
                $table->json('triage')->nullable();
                $table->text('triage_error')->nullable();
                $table->timestamp('triaged_at')->nullable();
                $table->longText('plan_md')->nullable();
                $table->text('decision_note')->nullable();
                $table->unsignedBigInteger('decided_by')->nullable();
                $table->timestamp('decided_at')->nullable();
                $table->text('agent_note')->nullable();
                $table->timestamps();

                $table->index(['status', 'created_at']);
                $table->index('user_id');
            });
        }

        if (! Schema::hasTable('software_request_attachments')) {
            Schema::create('software_request_attachments', function (Blueprint $table) {
                $table->id();
                $table->foreignId('software_request_id')->constrained('software_requests')->cascadeOnDelete();
                $table->string('kind', 10)->default('document');
                $table->string('original_name', 255);
                $table->string('mime', 100);
                $table->unsignedInteger('size');
                $table->string('s3_key', 500);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('software_request_events')) {
            Schema::create('software_request_events', function (Blueprint $table) {
                $table->id();
                $table->foreignId('software_request_id')->constrained('software_requests')->cascadeOnDelete();
                $table->unsignedBigInteger('user_id')->nullable();
                $table->string('type', 20);
                $table->text('body')->nullable();
                $table->json('meta')->nullable();
                $table->timestamp('created_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('software_request_events');
        Schema::dropIfExists('software_request_attachments');
        Schema::dropIfExists('software_requests');
    }
};

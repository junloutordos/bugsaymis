<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** SWR-2026-0039 Request Center. Release is manual; release_mode and attachments.kind are reserved for digital release. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rc_document_types', function (Blueprint $t) {
            $t->id();
            $t->string('code', 20)->unique();
            $t->string('name');
            $t->string('description', 500)->nullable();
            $t->json('audiences');
            $t->decimal('fee', 10, 2)->default(0);
            $t->string('fee_unit', 10)->default('flat');
            $t->string('arta_class', 20)->default('simple');
            $t->unsignedTinyInteger('processing_days');
            $t->string('release_mode', 10)->default('manual');
            $t->json('requirements');
            $t->boolean('is_active')->default(true);
            $t->json('defaults')->nullable();
            $t->timestamps();
        });

        Schema::create('rc_workflow_steps', function (Blueprint $t) {
            $t->id();
            $t->foreignId('document_type_id')->constrained('rc_document_types')->cascadeOnDelete();
            $t->unsignedSmallInteger('position');
            $t->string('name');
            $t->string('kind', 20);
            $t->string('role_name')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedInteger('target_minutes')->default(5);
            $t->timestamps();
        });

        Schema::create('rc_sequences', function (Blueprint $t) {
            $t->id();
            $t->char('series', 1)->unique();
            $t->unsignedInteger('next_seq')->default(1);
            $t->timestamps();
        });

        Schema::create('rc_requests', function (Blueprint $t) {
            $t->id();
            $t->string('number', 30)->unique();
            $t->char('series', 1)->index();
            $t->string('requester_kind', 20)->default('self');
            $t->string('requester_name');
            $t->string('scholar_name');
            $t->unsignedSmallInteger('batch_year')->nullable();
            $t->string('pisaysystem_id')->nullable()->index();
            $t->unsignedBigInteger('user_id')->nullable()->index();
            $t->string('email')->nullable()->index();
            $t->string('contact', 40)->nullable();
            $t->string('purpose', 500);
            $t->string('status', 20)->default('submitted')->index();
            $t->char('token_hash', 64)->unique();
            $t->string('token_nonce', 40)->default('');
            $t->timestamp('submitted_at');
            $t->timestamp('received_at')->nullable();
            $t->timestamp('ready_at')->nullable();
            $t->timestamp('released_at')->nullable();
            $t->unsignedBigInteger('released_by')->nullable();
            $t->string('claimed_by_name')->nullable();
            $t->string('id_presented')->nullable();
            $t->string('or_number', 60)->nullable();
            $t->date('or_date')->nullable();
            $t->decimal('amount_paid', 10, 2)->nullable();
            $t->string('status_reason', 1000)->nullable();
            $t->timestamp('privacy_consent_at')->nullable();
            $t->timestamps();
        });

        Schema::create('rc_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('request_id')->constrained('rc_requests')->cascadeOnDelete();
            $t->foreignId('document_type_id')->constrained('rc_document_types');
            $t->string('name');
            $t->decimal('fee', 10, 2);
            $t->string('fee_unit', 10);
            $t->unsignedSmallInteger('pages')->default(1);
            $t->string('arta_class', 20);
            $t->unsignedTinyInteger('processing_days');
            $t->string('release_mode', 10)->default('manual');
            $t->date('due_date')->nullable();
            $t->timestamp('paused_at')->nullable();
            $t->timestamp('disapproved_at')->nullable();
            $t->timestamps();
        });

        Schema::create('rc_item_steps', function (Blueprint $t) {
            $t->id();
            $t->foreignId('item_id')->constrained('rc_items')->cascadeOnDelete();
            $t->unsignedSmallInteger('position');
            $t->string('name');
            $t->string('kind', 20);
            $t->string('role_name')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('status', 10)->default('pending')->index();
            $t->unsignedBigInteger('completed_by')->nullable();
            $t->timestamp('completed_at')->nullable();
            $t->timestamp('notified_at')->nullable();
            $t->string('remarks', 1000)->nullable();
            $t->timestamps();
        });

        Schema::create('rc_attachments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('request_id')->constrained('rc_requests')->cascadeOnDelete();
            $t->string('kind', 12)->default('requirement');
            $t->unsignedBigInteger('item_id')->nullable();
            $t->string('requirement_key', 40)->nullable();
            $t->string('original_filename');
            $t->string('mime_type', 100);
            $t->unsignedInteger('file_size');
            $t->string('s3_path');
            $t->unsignedBigInteger('verified_by')->nullable();
            $t->timestamp('verified_at')->nullable();
            $t->timestamps();
        });

        Schema::create('rc_events', function (Blueprint $t) {
            $t->id();
            $t->foreignId('request_id')->constrained('rc_requests')->cascadeOnDelete();
            $t->unsignedBigInteger('item_id')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('action', 40);
            $t->string('from_status', 20)->nullable();
            $t->string('to_status', 20)->nullable();
            $t->string('remarks', 1000)->nullable();
            $t->timestamps();
        });

        Schema::create('rc_email_codes', function (Blueprint $t) {
            $t->id();
            $t->string('email')->index();
            $t->string('code_hash');
            $t->timestamp('expires_at');
            $t->unsignedTinyInteger('attempts')->default(0);
            $t->timestamp('consumed_at')->nullable();
            $t->timestamps();
        });

        Schema::create('rc_settings', function (Blueprint $t) {
            $t->id();
            $t->string('key', 60)->unique();
            $t->text('value')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['rc_settings', 'rc_email_codes', 'rc_events', 'rc_attachments', 'rc_item_steps', 'rc_items', 'rc_requests', 'rc_sequences', 'rc_workflow_steps', 'rc_document_types'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};

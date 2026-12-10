<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('policy_documents', function (Blueprint $table) {
            $table->id();
            $table->string('key', 40)->unique();
            $table->string('title', 150);
            $table->longText('draft_body');
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
        });

        // Published versions are never edited, so every acceptance points at the exact wording seen.
        Schema::create('policy_versions', function (Blueprint $table) {
            $table->id();
            $table->string('document_key', 40);
            $table->unsignedInteger('version');
            $table->string('title', 150);
            $table->longText('body');
            $table->boolean('requires_reacceptance')->default(true);
            $table->date('required_from')->nullable();
            $table->unsignedBigInteger('published_by')->nullable();
            $table->timestamp('published_at');
            $table->timestamps();

            $table->unique(['document_key', 'version']);
        });

        // subject_key is users.id for employees and students.pisaysystemID for students.
        Schema::create('policy_acceptances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('policy_version_id')->constrained('policy_versions');
            $table->string('subject_type', 10);
            $table->string('subject_key', 60);
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->timestamp('accepted_at');

            $table->unique(['policy_version_id', 'subject_type', 'subject_key'], 'policy_acceptances_subject_unique');
            $table->index(['subject_type', 'subject_key']);
        });

        // Append-only: the latest row per purpose is the current answer, earlier rows are the history.
        Schema::create('policy_consents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('policy_version_id')->constrained('policy_versions');
            $table->string('subject_type', 10);
            $table->string('subject_key', 60);
            $table->string('purpose', 40);
            $table->boolean('granted');
            $table->string('ip_address', 45)->nullable();
            $table->timestamp('decided_at');

            $table->index(['subject_type', 'subject_key', 'purpose'], 'policy_consents_subject_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('policy_consents');
        Schema::dropIfExists('policy_acceptances');
        Schema::dropIfExists('policy_versions');
        Schema::dropIfExists('policy_documents');
    }
};

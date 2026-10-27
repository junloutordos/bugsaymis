<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('student_audit_logs', function (Blueprint $table) {
            $table->bigIncrements('id');
            // Who acted. Students and parents are not rows in `users`, so the actor is typed.
            $table->string('actor_type', 20)->index();            // student | parent | guest
            $table->unsignedBigInteger('actor_id')->nullable();   // students.id or parent_contacts.id
            $table->string('actor_name')->nullable();             // snapshot, survives renames/deletes
            $table->string('actor_email')->nullable();            // Google/login email as presented
            // Which student the action concerned (the child, when a parent acts).
            $table->string('pisaysystem_id', 20)->nullable()->index();
            $table->string('channel', 10);                        // portal | atlasgo
            $table->string('category', 10);                       // auth | write | read
            $table->string('action');                             // route name or auth.* code
            $table->string('outcome', 10)->default('success');    // success | failed | denied
            $table->string('auditable_type')->nullable();
            $table->unsignedBigInteger('auditable_id')->nullable();
            $table->json('old_values')->nullable();
            $table->json('new_values')->nullable();
            $table->string('http_method', 8)->nullable();
            $table->unsignedSmallInteger('status_code')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->string('url')->nullable();
            $table->string('app_version', 20)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['actor_type', 'actor_id']);
            $table->index(['channel', 'category']);
            $table->index('action');
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('student_audit_logs');
    }
};

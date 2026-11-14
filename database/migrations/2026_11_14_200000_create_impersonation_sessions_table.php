<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('impersonation_sessions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('admin_id')->index();
            $table->string('kind', 10);                              // employee | student
            $table->unsignedBigInteger('target_id');                 // users.id or students.id, by kind
            $table->string('target_name');                           // snapshot: the record can be renamed or removed later
            $table->json('target_roles')->nullable();
            $table->string('reason', 255);
            $table->timestamp('started_at');
            $table->timestamp('expires_at');
            $table->timestamp('ended_at')->nullable();
            $table->string('end_reason', 20)->nullable();            // exited | expired | signed_out | account_closed
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->unsignedInteger('actions_count')->default(0);    // committed changes
            $table->unsignedInteger('rehearsals_count')->default(0); // signing / approving runs rolled back
            $table->unsignedInteger('blocked_count')->default(0);    // refused actions
            $table->unsignedInteger('mail_held_count')->default(0);  // emails held back
            $table->timestamps();

            $table->index('started_at');
            $table->index(['kind', 'target_id']);
        });

        Schema::table('audit_logs', function (Blueprint $table) {
            $table->unsignedBigInteger('impersonation_session_id')->nullable()->after('impersonator_id')->index();
        });

        Schema::table('student_audit_logs', function (Blueprint $table) {
            $table->unsignedBigInteger('impersonation_session_id')->nullable()->after('impersonator_id')->index();
        });
    }

    public function down(): void
    {
        Schema::table('student_audit_logs', function (Blueprint $table) {
            $table->dropIndex(['impersonation_session_id']);
            $table->dropColumn('impersonation_session_id');
        });
        Schema::table('audit_logs', function (Blueprint $table) {
            $table->dropIndex(['impersonation_session_id']);
            $table->dropColumn('impersonation_session_id');
        });
        Schema::dropIfExists('impersonation_sessions');
    }
};

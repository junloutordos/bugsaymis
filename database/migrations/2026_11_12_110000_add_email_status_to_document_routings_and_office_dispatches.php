<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// SWR-2026-0049: record whether the "routed / dispatched to you" email actually went out.
// Additive and nullable, so the running (blue) code is unaffected during a deploy.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('document_routings', function (Blueprint $table) {
            $table->string('email_status', 20)->nullable()->after('decision');
            $table->timestamp('emailed_at')->nullable()->after('email_status');
            $table->text('email_error')->nullable()->after('emailed_at');
        });

        Schema::table('document_office_dispatches', function (Blueprint $table) {
            $table->string('email_status', 20)->nullable()->after('sent_at');
            $table->timestamp('emailed_at')->nullable()->after('email_status');
            $table->text('email_error')->nullable()->after('emailed_at');
        });
    }

    public function down(): void
    {
        Schema::table('document_routings', function (Blueprint $table) {
            $table->dropColumn(['email_status', 'emailed_at', 'email_error']);
        });

        Schema::table('document_office_dispatches', function (Blueprint $table) {
            $table->dropColumn(['email_status', 'emailed_at', 'email_error']);
        });
    }
};

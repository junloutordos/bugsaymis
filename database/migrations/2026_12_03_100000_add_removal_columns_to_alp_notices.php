<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** SWR-2026-0064/0065: an attachment or a notice can be taken down; the row stays for the audit. Additive only. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('alp_notice_files', function (Blueprint $table) {
            $table->timestamp('removed_at')->nullable()->after('uploaded_by');
            $table->unsignedBigInteger('removed_by')->nullable()->after('removed_at');
        });

        Schema::table('alp_notices', function (Blueprint $table) {
            $table->timestamp('deleted_at')->nullable()->after('archive_reason');
            $table->unsignedBigInteger('deleted_by')->nullable()->after('deleted_at');
            $table->string('delete_reason', 500)->nullable()->after('deleted_by');
        });
    }

    public function down(): void
    {
        Schema::table('alp_notice_files', fn (Blueprint $table) => $table->dropColumn(['removed_at', 'removed_by']));
        Schema::table('alp_notices', fn (Blueprint $table) => $table->dropColumn(['deleted_at', 'deleted_by', 'delete_reason']));
    }
};

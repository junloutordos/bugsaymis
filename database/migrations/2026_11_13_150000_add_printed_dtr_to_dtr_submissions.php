<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dtr_submissions', function (Blueprint $table) {
            $table->foreignId('document_id')->nullable()->after('totals')->constrained('documents')->nullOnDelete();
            $table->timestamp('printed_filed_at')->nullable()->after('document_id');
            $table->timestamp('printed_received_at')->nullable()->after('printed_filed_at');
            $table->foreignId('printed_received_by')->nullable()->after('printed_received_at')->constrained('users')->nullOnDelete();
            $table->boolean('printed_attachments_complete')->nullable()->after('printed_received_by');
            $table->string('printed_receipt_note', 255)->nullable()->after('printed_attachments_complete');
        });
    }

    public function down(): void
    {
        Schema::table('dtr_submissions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('printed_received_by');
            $table->dropConstrainedForeignId('document_id');
            $table->dropColumn(['printed_filed_at', 'printed_received_at', 'printed_attachments_complete', 'printed_receipt_note']);
        });
    }
};

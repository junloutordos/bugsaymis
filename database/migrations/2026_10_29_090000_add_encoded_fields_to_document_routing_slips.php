<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('document_routing_slips', function (Blueprint $table) {
            // Records types the slip's hand-written annotations; OCD only uploads the signed scan (recorded_by).
            $table->foreignId('encoded_by')->nullable()->after('recorded_by')->constrained('users')->nullOnDelete();
            $table->timestamp('encoded_at')->nullable()->after('encoded_by');
        });
    }

    public function down(): void
    {
        Schema::table('document_routing_slips', function (Blueprint $table) {
            $table->dropConstrainedForeignId('encoded_by');
            $table->dropColumn('encoded_at');
        });
    }
};

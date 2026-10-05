<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('coa_visits', 'origin')) {
            return;
        }

        Schema::table('coa_visits', function (Blueprint $table) {
            // admin = encoded by Records/OCD; employee = requested by an employee for their guests
            $table->string('origin', 20)->default('admin')->after('status');
            $table->foreignId('decided_by')->nullable()->after('issued_at')->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable()->after('decided_by');
            $table->text('decision_remarks')->nullable()->after('decided_at');
            $table->index(['origin', 'status']);
        });
    }

    public function down(): void
    {
        Schema::table('coa_visits', function (Blueprint $table) {
            $table->dropIndex(['origin', 'status']);
            $table->dropConstrainedForeignId('decided_by');
            $table->dropColumn(['origin', 'decided_at', 'decision_remarks']);
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leave_applications', function (Blueprint $table) {
            $table->foreignId('cancellation_requested_by')->nullable()->after('source')
                ->constrained('users')->nullOnDelete();
            $table->timestamp('cancellation_requested_at')->nullable()->after('cancellation_requested_by');
            $table->text('cancellation_reason')->nullable()->after('cancellation_requested_at');
            // pending | approved | rejected — null means no cancellation has ever been requested
            $table->string('cancellation_status', 20)->nullable()->after('cancellation_reason');
            $table->foreignId('cancellation_decided_by')->nullable()->after('cancellation_status')
                ->constrained('users')->nullOnDelete();
            $table->timestamp('cancellation_decided_at')->nullable()->after('cancellation_decided_by');
            $table->text('cancellation_decision_remarks')->nullable()->after('cancellation_decided_at');
        });
    }

    public function down(): void
    {
        Schema::table('leave_applications', function (Blueprint $table) {
            $table->dropForeign(['cancellation_requested_by']);
            $table->dropForeign(['cancellation_decided_by']);
            $table->dropColumn([
                'cancellation_requested_by',
                'cancellation_requested_at',
                'cancellation_reason',
                'cancellation_status',
                'cancellation_decided_by',
                'cancellation_decided_at',
                'cancellation_decision_remarks',
            ]);
        });
    }
};

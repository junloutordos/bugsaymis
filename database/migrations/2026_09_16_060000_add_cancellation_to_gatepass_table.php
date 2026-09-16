<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gatepass', function (Blueprint $table) {
            $table->unsignedBigInteger('cancellation_requested_by')->nullable()->after('date_time_declined');
            $table->timestamp('cancellation_requested_at')->nullable()->after('cancellation_requested_by');
            $table->text('cancellation_reason')->nullable()->after('cancellation_requested_at');
            // pending | approved | rejected — null means no cancellation has ever been requested
            $table->string('cancellation_status', 20)->nullable()->after('cancellation_reason');
            $table->unsignedBigInteger('cancellation_decided_by')->nullable()->after('cancellation_status');
            $table->timestamp('cancellation_decided_at')->nullable()->after('cancellation_decided_by');
            $table->text('cancellation_decision_remarks')->nullable()->after('cancellation_decided_at');

            $table->foreign('cancellation_requested_by')->references('id')->on('users')->nullOnDelete();
            $table->foreign('cancellation_decided_by')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('gatepass', function (Blueprint $table) {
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

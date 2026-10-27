<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('access_delegations', function (Blueprint $table) {
            $table->id();

            $table->foreignId('delegator_id')->constrained('users')->cascadeOnDelete()
                ->comment('The employee whose work is being covered (e.g. a teacher on leave)');
            $table->foreignId('delegate_id')->constrained('users')->cascadeOnDelete()
                ->comment('The employee covering. Stays logged in as themselves and signs with their own PIN');

            $table->json('modules')->comment('Module keys covered: class_records, ila, wat, homeroom_attendance');

            $table->date('starts_on');
            $table->date('ends_on')->nullable()->comment('NULL = open-ended until an Administrator ends it');

            $table->string('status', 20)->default('active'); // active | ended
            $table->text('reason')->nullable();

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('ended_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('ended_at')->nullable();
            $table->text('end_reason')->nullable();

            $table->timestamps();

            $table->index(['delegate_id', 'status'], 'idx_delegation_delegate_status');
            $table->index(['delegator_id', 'status'], 'idx_delegation_delegator_status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('access_delegations');
    }
};

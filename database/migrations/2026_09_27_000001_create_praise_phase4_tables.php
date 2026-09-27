<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('praise_system_forwards', function (Blueprint $table) {
            $table->id();
            $table->foreignId('nomination_id')->unique()->constrained('praise_nominations')->cascadeOnDelete();
            $table->foreignId('forwarded_by')->constrained('users')->cascadeOnDelete();
            $table->timestamp('forwarded_at');
            $table->enum('status', ['submitted', 'approved', 'rejected', 'deferred'])->default('submitted');
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->text('remarks')->nullable();
            $table->timestamps();

            $table->index('status');
        });

        Schema::create('praise_appeals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('nomination_id')->constrained('praise_nominations')->cascadeOnDelete();
            $table->enum('scope', ['campus', 'system']);
            $table->foreignId('filed_by')->constrained('users')->cascadeOnDelete();
            $table->timestamp('filed_at');
            $table->text('reason');
            $table->enum('status', ['pending', 'denied', 'granted'])->default('pending');
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->text('decision_remarks')->nullable();
            $table->timestamps();

            $table->index(['nomination_id', 'scope', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('praise_appeals');
        Schema::dropIfExists('praise_system_forwards');
    }
};

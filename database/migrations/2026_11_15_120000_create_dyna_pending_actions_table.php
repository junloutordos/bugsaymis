<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dyna_pending_actions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('conversation_id')->nullable()->constrained('dyna_conversations')->nullOnDelete();
            $table->string('tool', 64);
            $table->json('input');
            $table->json('preview');
            $table->enum('risk', ['low', 'medium', 'high']);
            $table->enum('status', ['pending', 'confirmed', 'cancelled', 'expired', 'failed'])->default('pending');
            $table->enum('confirmed_via', ['tap', 'voice', 'auto'])->nullable();
            $table->json('result')->nullable();
            $table->timestamp('expires_at');
            $table->timestamps();
            $table->index(['user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dyna_pending_actions');
    }
};

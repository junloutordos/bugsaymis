<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dyna_usage', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->date('date');
            $table->unsignedInteger('questions')->default(0);
            $table->unsignedBigInteger('input_tokens')->default(0);
            $table->unsignedBigInteger('output_tokens')->default(0);
            $table->decimal('est_cost_usd', 10, 4)->default(0);
            $table->timestamps();
            $table->unique(['user_id', 'date']);
        });

        Schema::create('dyna_feedback', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('dyna_message_id')->constrained('dyna_messages')->cascadeOnDelete();
            $table->enum('rating', ['up', 'down']);
            $table->timestamps();
            $table->unique(['user_id', 'dyna_message_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dyna_feedback');
        Schema::dropIfExists('dyna_usage');
    }
};

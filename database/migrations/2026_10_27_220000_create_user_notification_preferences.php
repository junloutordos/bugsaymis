<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per (user, category) only when the user deviates from the default.
        Schema::create('user_notification_preferences', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('category', 40);
            $table->boolean('in_app')->default(true);
            $table->boolean('email')->default(true);
            $table->timestamps();

            $table->unique(['user_id', 'category']);
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });

        Schema::create('user_notification_settings', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->unique();
            $table->boolean('dnd_enabled')->default(false);          // manual pause switch
            $table->timestamp('dnd_until')->nullable();              // null + enabled = until turned off
            $table->boolean('quiet_enabled')->default(false);        // recurring quiet hours
            $table->time('quiet_start')->nullable();
            $table->time('quiet_end')->nullable();
            $table->json('quiet_days')->nullable();                  // [0..6], 0 = Sunday; null = every day
            $table->timestamps();

            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_notification_settings');
        Schema::dropIfExists('user_notification_preferences');
    }
};

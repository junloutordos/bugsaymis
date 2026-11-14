<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('calendar_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('title', 200);
            $table->text('description')->nullable();
            $table->string('location')->nullable();
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->boolean('all_day')->default(false);
            $table->string('color', 20)->default('indigo');
            $table->string('google_event_id')->nullable();
            $table->string('google_etag')->nullable();
            $table->dateTime('google_updated_at')->nullable();
            $table->string('sync_status', 20)->default('local_only');
            $table->string('source', 20)->default('atlas');
            $table->timestamps();

            $table->index(['user_id', 'starts_at']);
            $table->index(['user_id', 'google_event_id']);
        });

        Schema::create('calendar_event_reminders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('calendar_event_id')->constrained('calendar_events')->cascadeOnDelete();
            $table->unsignedInteger('minutes_before');
            $table->json('channels');
            $table->dateTime('remind_at')->index();
            $table->dateTime('sent_at')->nullable();
            $table->timestamps();
        });

        Schema::create('google_calendar_connections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('google_email');
            $table->text('refresh_token')->nullable();
            $table->text('access_token')->nullable();
            $table->dateTime('expires_at')->nullable();
            $table->string('scopes', 500)->nullable();
            $table->text('sync_token')->nullable();
            $table->dateTime('last_synced_at')->nullable();
            $table->dateTime('last_opened_at')->nullable();
            $table->string('status', 20)->default('connected');
            $table->text('last_error')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('google_calendar_connections');
        Schema::dropIfExists('calendar_event_reminders');
        Schema::dropIfExists('calendar_events');
    }
};

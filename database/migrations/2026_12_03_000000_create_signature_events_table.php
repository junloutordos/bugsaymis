<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Append-only: when, where and how each employee's digital signature was used.
        Schema::create('signature_events', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('digital_signature_id')->nullable()->unique();
            $table->string('signable_type')->nullable();
            $table->unsignedBigInteger('signable_id')->nullable();
            $table->string('document_title')->nullable();
            $table->string('module', 80);
            $table->string('route_name')->nullable();
            $table->string('method', 16);
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 512)->nullable();
            $table->timestamp('occurred_at');
            $table->timestamp('created_at')->nullable();
            $table->index(['user_id', 'occurred_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('signature_events');
    }
};

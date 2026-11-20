<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Student e-signature credentials. Students live in a legacy read-only table, so their signing
 * secrets get their own tables (student_id is a soft reference, like other student tables).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('student_signature_credentials', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('student_id')->unique();
            $table->string('pin_hash')->nullable();
            $table->unsignedBigInteger('signature_image_id')->nullable();
            $table->timestamp('locked_at')->nullable();
            $table->timestamp('credentials_changed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('student_signature_images', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('student_id')->index();
            $table->string('s3_key');
            $table->string('source', 10); // drawn | uploaded
            $table->char('sha256', 64);
            $table->timestamp('superseded_at')->nullable();
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('student_signature_events', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('student_id')->index();
            $table->string('action', 40);
            $table->json('meta')->nullable();
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('student_signature_events');
        Schema::dropIfExists('student_signature_images');
        Schema::dropIfExists('student_signature_credentials');
    }
};

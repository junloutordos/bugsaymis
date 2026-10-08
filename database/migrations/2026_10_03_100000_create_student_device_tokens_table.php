<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Push token for an AtlasGo student. Google-login students have no
     * student_credentials row (that table is for the email+password path), so
     * their token had nowhere to be stored. Additive: nothing is read from here
     * until this deploy's code is live; credential tokens remain a fallback.
     */
    public function up(): void
    {
        if (Schema::hasTable('student_device_tokens')) {
            return;
        }

        Schema::create('student_device_tokens', function (Blueprint $table) {
            $table->id();
            // References students.id (legacy table — no FK constraint)
            $table->unsignedBigInteger('student_id')->unique();
            $table->string('fcm_token', 500);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('student_device_tokens');
    }
};

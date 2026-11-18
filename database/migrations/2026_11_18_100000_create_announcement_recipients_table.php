<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('announcement_recipients', function (Blueprint $table) {
            $table->id();
            $table->foreignId('announcement_id')->constrained('announcements')->cascadeOnDelete();
            $table->string('recipient_type', 10); // staff | student | parent
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedInteger('student_id')->nullable();
            $table->unsignedBigInteger('parent_contact_id')->nullable();
            $table->string('name')->nullable();   // snapshot at publish time
            $table->string('email')->nullable();  // snapshot at publish time
            $table->string('email_status', 20)->default('pending'); // pending | sent | failed | skipped
            $table->timestamp('emailed_at')->nullable();
            $table->text('email_error')->nullable();
            $table->timestamps();

            $table->index(['announcement_id', 'email_status']);
            $table->index(['announcement_id', 'recipient_type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('announcement_recipients');
    }
};

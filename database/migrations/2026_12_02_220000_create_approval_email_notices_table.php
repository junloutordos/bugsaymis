<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What each approver has already been told about. user_id 0 / item_type 'baseline' marks the first run.
        Schema::create('approval_email_notices', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('item_type', 64);
            $table->unsignedBigInteger('item_id');
            $table->string('stage', 64);
            $table->timestamp('created_at')->nullable();
            $table->unique(['user_id', 'item_type', 'item_id', 'stage'], 'approval_notice_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('approval_email_notices');
    }
};

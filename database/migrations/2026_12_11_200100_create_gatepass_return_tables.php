<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gatepass_return_reminders', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('sent_by')->nullable();
            $table->string('kind', 20); // manual | auto | blocked_print
            $table->json('gatepass_ids');
            $table->date('sent_on');
            $table->timestamps();
            $table->index(['user_id', 'sent_on']);
        });

        Schema::create('dtr_print_releases', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->index();
            $table->json('gatepass_ids');
            $table->string('reason', 500);
            $table->unsignedBigInteger('released_by');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dtr_print_releases');
        Schema::dropIfExists('gatepass_return_reminders');
    }
};

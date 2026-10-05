<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('student_infraction_notices')) {
            return;
        }

        Schema::create('student_infraction_notices', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('student_id');
            $table->string('item_key', 64);
            $table->timestamp('notified_at');

            $table->unique(['student_id', 'item_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('student_infraction_notices');
    }
};

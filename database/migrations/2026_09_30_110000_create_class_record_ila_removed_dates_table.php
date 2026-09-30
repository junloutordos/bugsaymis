<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Tombstones for auto-generated ILA dates a teacher deliberately
        // removed, so class-record:generate-ila-dates doesn't re-create them.
        Schema::create('class_record_ila_removed_dates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('class_record_quarter_id')
                ->constrained('class_record_quarters')
                ->cascadeOnDelete();
            $table->date('date');
            $table->timestamps();

            $table->unique(['class_record_quarter_id', 'date'], 'ila_removed_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('class_record_ila_removed_dates');
    }
};

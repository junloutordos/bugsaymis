<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hazard_exposure_notes', function (Blueprint $table) {
            $table->id();

            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->date('period_from');
            $table->date('period_to');

            $table->text('note')->nullable()
                ->comment('HR-authored remarks not derivable from DTR data, e.g. "No accomplishment report."');
            $table->boolean('is_reclassification_pending')->default(false)
                ->comment('Certificate of Actual Exposure (CAE) attached in support of reclassification');

            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();

            $table->timestamps();

            $table->unique(['user_id', 'period_from', 'period_to'], 'uniq_hen_user_period');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hazard_exposure_notes');
    }
};

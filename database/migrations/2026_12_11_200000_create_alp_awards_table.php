<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // SWR-2026-0085: each club's record of winnings for a school year.
        Schema::create('alp_awards', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('alp_program_cycle_id')->index();
            $table->string('title');
            $table->date('date_received');
            $table->string('classification', 40);
            $table->string('classification_other', 100)->nullable();
            $table->string('placement', 40);
            $table->string('level', 40);
            $table->string('recipient');
            $table->string('field', 40);
            $table->string('field_other', 100)->nullable();
            $table->string('awarding_body');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('alp_awards');
    }
};

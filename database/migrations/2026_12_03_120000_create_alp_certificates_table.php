<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('alp_certificates', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('alp_program_cycle_id')->index();
            $table->unsignedBigInteger('alp_membership_id')->unique();
            $table->string('certificate_no', 60)->unique();
            $table->string('status', 30)->default('pending_coordinator')->index();
            $table->json('data');
            $table->unsignedBigInteger('prepared_by');
            $table->timestamp('submitted_at')->nullable();
            $table->date('given_on')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('alp_certificates');
    }
};

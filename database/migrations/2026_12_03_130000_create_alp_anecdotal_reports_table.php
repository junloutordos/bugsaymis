<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('alp_anecdotal_reports', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('alp_program_cycle_id')->index();
            $table->unsignedBigInteger('alp_membership_id')->index();
            $table->string('quarter', 20);
            $table->text('narrative');
            $table->string('status', 30)->default('draft')->index();
            $table->unsignedBigInteger('prepared_by');
            $table->timestamp('adviser_signed_at')->nullable();
            // The parent/guardian's secure link: only the hash of the token is kept.
            $table->string('token_hash', 64)->nullable()->index();
            $table->timestamp('token_expires_at')->nullable();
            $table->unsignedTinyInteger('failed_attempts')->default(0);
            $table->string('parent_name', 150)->nullable();
            $table->string('parent_relationship', 30)->nullable();
            $table->timestamp('parent_signed_at')->nullable();
            $table->string('parent_ip', 45)->nullable();
            $table->text('cid_remarks')->nullable();
            $table->timestamp('noted_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('alp_anecdotal_reports');
    }
};

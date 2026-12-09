<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Fingerprints of every signed PDF the system hands out, so an uploaded copy can be checked byte for byte. Additive. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('issued_pdfs', function (Blueprint $table) {
            $table->id();
            $table->char('sha256', 64);
            $table->string('signable_type', 120);
            $table->unsignedBigInteger('signable_id');
            $table->unsignedSmallInteger('signature_count')->default(0)->comment('Signatures on the document when this file was issued');
            $table->unsignedInteger('size_bytes');
            $table->unsignedBigInteger('issued_by')->nullable();
            $table->timestamp('issued_at');
            $table->string('seal_type', 8)->comment('kms or hmac');
            $table->text('seal');
            $table->timestamps();

            $table->unique(['sha256', 'signable_type', 'signable_id'], 'issued_pdfs_file_doc_unique');
            $table->index('sha256');
            $table->index(['signable_type', 'signable_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('issued_pdfs');
    }
};

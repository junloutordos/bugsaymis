<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('alp_downloadables', function (Blueprint $table) {
            $table->id();
            $table->string('title', 150);
            $table->string('description', 500)->nullable();
            $table->string('file_name', 200);
            $table->string('file_id', 400);
            $table->unsignedInteger('size_bytes');
            $table->unsignedBigInteger('uploaded_by');
            $table->timestamp('removed_at')->nullable()->index();
            $table->unsignedBigInteger('removed_by')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('alp_downloadables');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('atlas_usage_hourly', function (Blueprint $table) {
            $table->id();
            $table->dateTime('hour_bucket');
            $table->string('module_key', 100);
            $table->unsignedBigInteger('user_id')->nullable(); // null = students & parents (aggregated)
            $table->string('role_name', 100);
            $table->unsignedInteger('requests')->default(0);
            $table->unsignedInteger('error_count')->default(0);
            $table->unsignedBigInteger('total_ms')->default(0);
            $table->unsignedBigInteger('db_ms')->default(0);

            // NULL user_id rows are kept unique by the rollup command (MySQL allows duplicate NULLs here).
            $table->unique(['hour_bucket', 'module_key', 'user_id', 'role_name'], 'atlas_usage_hourly_unique');
            $table->index('hour_bucket');
            $table->index('module_key');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('atlas_usage_hourly');
    }
};

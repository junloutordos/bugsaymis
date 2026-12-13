<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('atlas_presence_hourly', function (Blueprint $table) {
            $table->id();
            $table->dateTime('hour_bucket');
            $table->string('place_key', 120);
            $table->string('place_label', 130);
            $table->decimal('lat', 5, 1)->nullable();
            $table->decimal('lon', 5, 1)->nullable();
            $table->boolean('campus')->default(false);
            $table->string('audience', 10);
            $table->string('device', 10);
            $table->string('os', 20);
            $table->unsignedInteger('peak_sessions')->default(0);
            $table->unsignedInteger('peak_people')->default(0);
            $table->unique(['hour_bucket', 'place_key', 'audience', 'device', 'os'], 'atlas_presence_hourly_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('atlas_presence_hourly');
    }
};

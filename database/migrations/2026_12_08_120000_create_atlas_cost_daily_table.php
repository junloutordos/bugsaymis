<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('atlas_cost_daily', function (Blueprint $table) {
            $table->id();
            $table->date('usage_date'); // Cost Explorer dates are UTC, stored as given
            $table->string('service', 150);
            $table->decimal('amount', 12, 4);
            $table->string('unit', 8)->default('USD');
            $table->timestamp('fetched_at')->nullable();

            $table->unique(['usage_date', 'service']);
            $table->index('usage_date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('atlas_cost_daily');
    }
};

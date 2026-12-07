<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dtr_records', function (Blueprint $table) {
            // Punches rendered on a rest day or a whole-day holiday / work suspension.
            // Basis for COS overtime, Plantilla Teaching service credit and Plantilla CTO.
            $table->boolean('is_rest_day_work')->default(false)->after('day_type');
        });
    }

    public function down(): void
    {
        Schema::table('dtr_records', function (Blueprint $table) {
            $table->dropColumn('is_rest_day_work');
        });
    }
};

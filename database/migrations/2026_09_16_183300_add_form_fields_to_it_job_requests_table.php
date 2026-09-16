<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('it_job_requests', function (Blueprint $table) {
            $table->string('repair_location')->nullable()->after('recommendation');
            $table->json('recommendation_categories')->nullable()->after('repair_location');
            $table->string('completion_status')->nullable()->after('completed_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('it_job_requests', function (Blueprint $table) {
            $table->dropColumn(['repair_location', 'recommendation_categories', 'completion_status']);
        });
    }
};

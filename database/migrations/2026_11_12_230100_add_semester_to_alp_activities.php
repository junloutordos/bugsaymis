<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('alp_activities', function (Blueprint $table) {
            $table->string('semester', 10)->nullable()->after('end_time');
        });
    }

    public function down(): void
    {
        Schema::table('alp_activities', function (Blueprint $table) {
            $table->dropColumn('semester');
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employee_functions', function (Blueprint $table) {
            $table->foreignId('catalog_id')->nullable()->after('sync_source_key')
                ->constrained('employee_function_catalog')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('employee_functions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('catalog_id');
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employee_function_catalog', function (Blueprint $table) {
            // non_teaching = Non-Teaching personnel (the original behaviour, so existing entries are unchanged)
            // teaching     = Teaching personnel (Support functions only)
            // both         = every employee category (Support functions only)
            $table->string('applies_to', 16)->default('non_teaching')->after('emp_categories');
        });
    }

    public function down(): void
    {
        Schema::table('employee_function_catalog', function (Blueprint $table) {
            $table->dropColumn('applies_to');
        });
    }
};

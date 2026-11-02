<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payroll_periods', function (Blueprint $table) {
            $table->string('source', 10)->default('mis')->after('status');     // mis | import
        });

        Schema::create('payroll_variance_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('period_id')->constrained('payroll_periods')->cascadeOnDelete();
            $table->string('filename');
            $table->string('s3_key')->nullable();
            $table->string('sheet_name', 100);
            $table->json('summary');
            $table->json('details');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_variance_runs');
        Schema::table('payroll_periods', fn (Blueprint $t) => $t->dropColumn('source'));
    }
};

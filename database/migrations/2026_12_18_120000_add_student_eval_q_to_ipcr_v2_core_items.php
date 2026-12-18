<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ipcr_v2_core_items', function (Blueprint $table) {
            // Frozen copy of the student teaching-evaluation result, written when the IPCR is rated.
            $table->decimal('student_eval_q', 3, 2)->nullable()->after('quality_rating');
        });
    }

    public function down(): void
    {
        Schema::table('ipcr_v2_core_items', function (Blueprint $table) {
            $table->dropColumn('student_eval_q');
        });
    }
};

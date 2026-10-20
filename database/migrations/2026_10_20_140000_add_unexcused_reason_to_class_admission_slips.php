<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('class_admission_slips', function (Blueprint $table) {
            $table->string('unexcused_reason', 30)->nullable()->after('excused_status');
            $table->string('unexcused_reason_other', 255)->nullable()->after('unexcused_reason');
        });
    }

    public function down(): void
    {
        Schema::table('class_admission_slips', function (Blueprint $table) {
            $table->dropColumn(['unexcused_reason', 'unexcused_reason_other']);
        });
    }
};

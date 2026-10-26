<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('error_reports', 'reporter_notified_at')) {
            return;
        }

        Schema::table('error_reports', function (Blueprint $table) {
            $table->timestamp('reporter_notified_at')->nullable()->after('resolved_at');
        });
    }

    public function down(): void
    {
        Schema::table('error_reports', function (Blueprint $table) {
            $table->dropColumn('reporter_notified_at');
        });
    }
};

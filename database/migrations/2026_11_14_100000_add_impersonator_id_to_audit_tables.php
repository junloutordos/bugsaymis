<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('audit_logs', function (Blueprint $table) {
            $table->unsignedBigInteger('impersonator_id')->nullable()->after('user_id')->index();
        });

        Schema::table('student_audit_logs', function (Blueprint $table) {
            $table->unsignedBigInteger('impersonator_id')->nullable()->after('pisaysystem_id')->index();
        });
    }

    public function down(): void
    {
        Schema::table('audit_logs', function (Blueprint $table) {
            $table->dropIndex(['impersonator_id']);
            $table->dropColumn('impersonator_id');
        });

        Schema::table('student_audit_logs', function (Blueprint $table) {
            $table->dropIndex(['impersonator_id']);
            $table->dropColumn('impersonator_id');
        });
    }
};

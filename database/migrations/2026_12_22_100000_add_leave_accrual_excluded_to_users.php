<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('leave_accrual_excluded')->default(false)->after('payroll_excluded');
        });

        // The Campus Director's leave is kept on the office account; this is her second account.
        DB::table('users')->where('email', 'mcpatacsil@crc.pshs.edu.ph')->update(['leave_accrual_excluded' => true]);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('leave_accrual_excluded');
        });
    }
};

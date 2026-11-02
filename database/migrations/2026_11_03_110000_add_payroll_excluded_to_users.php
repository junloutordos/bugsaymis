<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Marks a role/office account (for example a division chief's second login) that must never be paid:
 * the same person is paid through their personal account. Additive, so blue-green safe.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('users', 'payroll_excluded')) {
            return;
        }

        Schema::table('users', function (Blueprint $table) {
            $table->boolean('payroll_excluded')->default(false)->after('status');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'payroll_excluded')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('payroll_excluded');
            });
        }
    }
};

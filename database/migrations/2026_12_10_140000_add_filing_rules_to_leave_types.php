<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Configurable date-of-filing rules per leave type (additive: old code ignores the new columns).
 * min_days_notice already exists and is reused as "file at least N calendar days before the first leave date".
 */
return new class extends Migration
{
    /** Leave codes whose first date may not be before the filing date at all (formal / advance-only). */
    private const NO_PAST = ['STUDY', 'MONO', 'TL', 'AWOL'];

    /** Codes that take no date picker range (single-day or entitlement-style entries). */
    private const NO_RANGE = ['CTO', 'MONO', 'AWOL'];

    /** Codes counted in calendar days (weekends and holidays included). */
    private const CALENDAR_DAYS = ['ML', 'PL'];

    public function up(): void
    {
        Schema::table('leave_types', function (Blueprint $table) {
            $table->unsignedSmallInteger('max_days_after')->default(30)->after('min_days_notice')
                ->comment('How many calendar days before the filing date the first leave date may be; 0 = no past dates');
            $table->boolean('allows_late_filing')->default(true)->after('max_days_after')
                ->comment('False = refuse short-notice and past-dated filings outright');
            $table->boolean('allow_date_range')->default(true)->after('allows_late_filing')
                ->comment('Show the From/To range picker on the filing form');
            $table->boolean('counts_calendar_days')->default(false)->after('allow_date_range')
                ->comment('True = weekends and holidays count as leave days (Maternity, Paternity)');
        });

        Schema::table('leave_applications', function (Blueprint $table) {
            $table->string('filing_flag', 20)->nullable()->after('status')
                ->comment('short_notice | late: set when filed inside the notice period or after the first leave date');
        });

        DB::table('leave_types')->whereIn('code', self::NO_PAST)->update(['max_days_after' => 0]);
        DB::table('leave_types')->whereIn('code', self::NO_RANGE)->update(['allow_date_range' => false]);
        DB::table('leave_types')->whereIn('code', self::CALENDAR_DAYS)->update(['counts_calendar_days' => true]);

        $this->seedPermission();
    }

    public function down(): void
    {
        Schema::table('leave_applications', function (Blueprint $table) {
            $table->dropColumn('filing_flag');
        });
        Schema::table('leave_types', function (Blueprint $table) {
            $table->dropColumn(['max_days_after', 'allows_late_filing', 'allow_date_range', 'counts_calendar_days']);
        });

        $id = DB::table('permissions')->where('name', 'hr.leave.rules.manage')->value('id');
        if ($id) {
            DB::table('permission_role')->where('permission_id', $id)->delete();
            DB::table('permissions')->where('id', $id)->delete();
        }
    }

    private function seedPermission(): void
    {
        $name = 'hr.leave.rules.manage';
        $id = DB::table('permissions')->where('name', $name)->value('id')
            ?? DB::table('permissions')->insertGetId([
                'name' => $name, 'module' => 'HR',
                'description' => 'Edit the date-of-filing rules and range/day-count settings of each leave type',
                'created_at' => now(), 'updated_at' => now(),
            ]);

        // Administrator, plus every role that already manages leave credits (the HR officers).
        $managers = DB::table('permissions')->where('name', 'hr.leave.credits.manage')->value('id');
        $roleIds = DB::table('roles')->where('name', 'Administrator')->pluck('id');
        if ($managers) {
            $roleIds = $roleIds->merge(DB::table('permission_role')->where('permission_id', $managers)->pluck('role_id'));
        }

        foreach ($roleIds->unique() as $roleId) {
            if (! DB::table('permission_role')->where('permission_id', $id)->where('role_id', $roleId)->exists()) {
                DB::table('permission_role')->insert(['permission_id' => $id, 'role_id' => $roleId]);
            }
        }
    }
};

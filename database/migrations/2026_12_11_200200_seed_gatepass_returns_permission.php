<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Granted to Administrator and to every role that can already cancel any gate pass (HR). */
return new class extends Migration
{
    private const NAME = 'hr.gatepass.returns.manage';

    public function up(): void
    {
        $id = DB::table('permissions')->where('name', self::NAME)->value('id')
            ?? DB::table('permissions')->insertGetId([
                'name' => self::NAME, 'module' => 'HR',
                'description' => 'Manage unreturned gate passes: report, reminders, waivers and DTR print releases',
                'created_at' => now(), 'updated_at' => now(),
            ]);

        $roleIds = DB::table('permission_role')
            ->join('permissions', 'permissions.id', '=', 'permission_role.permission_id')
            ->where('permissions.name', 'hr.gatepass.cancel.force')
            ->pluck('permission_role.role_id')
            ->merge(DB::table('roles')->where('name', 'Administrator')->pluck('id'))
            ->unique();

        foreach ($roleIds as $roleId) {
            if (! DB::table('permission_role')->where('permission_id', $id)->where('role_id', $roleId)->exists()) {
                DB::table('permission_role')->insert(['permission_id' => $id, 'role_id' => $roleId]);
            }
        }
    }

    public function down(): void
    {
        $ids = DB::table('permissions')->where('name', self::NAME)->pluck('id');
        DB::table('permission_role')->whereIn('permission_id', $ids)->delete();
        DB::table('permissions')->whereIn('id', $ids)->delete();
    }
};

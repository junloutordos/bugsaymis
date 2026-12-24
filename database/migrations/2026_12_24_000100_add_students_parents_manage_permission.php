<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Editing parent contacts needed only the permission to VIEW gate attendance. It gets its own permission, given to the
 * roles that already manage gate attendance in full. Additive; safe to run twice.
 */
return new class extends Migration
{
    private const NAME = 'students.parents.manage';

    public function up(): void
    {
        DB::table('permissions')->insertOrIgnore([
            'name' => self::NAME,
            'module' => 'Student Attendance',
            'description' => 'Add, edit and remove parent contacts (includes the email a parent signs in with)',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $permissionId = DB::table('permissions')->where('name', self::NAME)->value('id');

        $roleIds = DB::table('permission_role')
            ->join('permissions', 'permissions.id', '=', 'permission_role.permission_id')
            ->where('permissions.name', 'students.attendance.manage')
            ->pluck('permission_role.role_id');

        foreach ($roleIds as $roleId) {
            DB::table('permission_role')->insertOrIgnore(['permission_id' => $permissionId, 'role_id' => $roleId]);
        }
    }

    public function down(): void
    {
        DB::table('permissions')->where('name', self::NAME)->delete();
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Permission for the Rating Chain screen, for HR and Administrator. Additive; safe to run twice. */
return new class extends Migration
{
    private const NAME = 'ipcr.v2.rating-chain.manage';

    public function up(): void
    {
        DB::table('permissions')->insertOrIgnore([
            'name' => self::NAME,
            'module' => 'IPCR V2',
            'description' => 'Set who rates whom on the IPCR',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $permissionId = DB::table('permissions')->where('name', self::NAME)->value('id');

        foreach (DB::table('roles')->whereIn('name', ['HR', 'Administrator'])->pluck('id') as $roleId) {
            DB::table('permission_role')->insertOrIgnore(['permission_id' => $permissionId, 'role_id' => $roleId]);
        }
    }

    public function down(): void
    {
        DB::table('permissions')->where('name', self::NAME)->delete();
    }
};

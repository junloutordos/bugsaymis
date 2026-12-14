<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const NAME = 'atlas.watchtower.security';

    public function up(): void
    {
        $id = DB::table('permissions')->where('name', self::NAME)->value('id')
            ?? DB::table('permissions')->insertGetId([
                'name' => self::NAME,
                'module' => 'Atlas',
                'description' => 'View threat signals (refused requests, sign-in failures, AWS alerts) in Atlas WatchTower',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

        $admin = DB::table('roles')->where('name', 'Administrator')->first();
        if ($admin && ! DB::table('permission_role')->where('permission_id', $id)->where('role_id', $admin->id)->exists()) {
            DB::table('permission_role')->insert(['permission_id' => $id, 'role_id' => $admin->id]);
        }
    }

    public function down(): void
    {
        $ids = DB::table('permissions')->where('name', self::NAME)->pluck('id');
        DB::table('permission_role')->whereIn('permission_id', $ids)->delete();
        DB::table('permissions')->whereIn('id', $ids)->delete();
    }
};

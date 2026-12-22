<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Only the Campus Director can record the Director's signature on an IPCR, so the OCD role must hold the permission
 * that opens that page. Additive; no down(), because the role may already have held it before this ran.
 */
return new class extends Migration
{
    private const NAME = 'ipcr.v2.approve';

    public function up(): void
    {
        $role = DB::table('roles')->where('name', 'OCD')->first();
        if (! $role) {
            return;
        }

        $id = DB::table('permissions')->where('name', self::NAME)->value('id')
            ?? DB::table('permissions')->insertGetId([
                'name' => self::NAME,
                'module' => 'IPCR V2',
                'description' => 'Approve IPCR V2 submissions',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

        DB::table('permission_role')->insertOrIgnore(['permission_id' => $id, 'role_id' => $role->id]);
    }

    public function down(): void {}
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Data migration (prod auto-migrates but never auto-seeds): wsp.file lets a teacher file a Work
 * Substitution Plan; wsp.view_all lets HR / MIS read every plan. Approval is not a permission —
 * it follows the teacher's unit head (Office.unit_head), snapshotted on each plan.
 */
return new class extends Migration
{
    private const GRANTS = [
        'wsp.file' => ['Faculty'],
        'wsp.view_all' => ['HR', 'MIS', 'CID Chief'],
    ];

    public function up(): void
    {
        $descriptions = [
            'wsp.file' => 'File Work Substitution Plans for own classes',
            'wsp.view_all' => 'View every Work Substitution Plan',
        ];

        foreach (self::GRANTS as $name => $roles) {
            $permissionId = DB::table('permissions')->where('name', $name)->value('id')
                ?? DB::table('permissions')->insertGetId([
                    'name' => $name,
                    'module' => 'Work Substitution',
                    'description' => $descriptions[$name],
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

            foreach (DB::table('roles')->whereIn('name', $roles)->pluck('id') as $roleId) {
                DB::table('permission_role')->insertOrIgnore(['permission_id' => $permissionId, 'role_id' => $roleId]);
            }
        }
    }

    public function down(): void
    {
        $ids = DB::table('permissions')->whereIn('name', array_keys(self::GRANTS))->pluck('id');
        DB::table('permission_role')->whereIn('permission_id', $ids)->delete();
        DB::table('permissions')->whereIn('id', $ids)->delete();
    }
};

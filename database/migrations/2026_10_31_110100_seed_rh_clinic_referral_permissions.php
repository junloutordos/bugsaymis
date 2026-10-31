<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * SWR-2026-0017 — permissions for the Dormers Clinic Referral workflow.
 * Role assignments are only a starting point; adjust under Access Control (/admin/access).
 */
return new class extends Migration
{
    /** permission => [description, roles that get it] */
    private array $permissions = [
        'rh.clinic-referrals.submit' => [
            'File a clinic referral during the nightly roving',
            ['Dorm Manager'],
        ],
        'rh.clinic-referrals.view-own' => [
            'View the clinic referrals you filed',
            ['Dorm Manager'],
        ],
        'rh.clinic-referrals.view-all' => [
            'View the status of every clinic referral in your hall (Dormitory Manager)',
            ['Dorm Manager'],
        ],
        'rh.clinic-referrals.acknowledge' => [
            'Acknowledge clinic referrals addressed to you (Clinic Nurse)',
            ['Nurse'],
        ],
        'rh.clinic-referrals.concur' => [
            'Concur with acknowledged clinic referrals (SSD Chief)',
            ['SSD Chief'],
        ],
        'rh.clinic-referrals.export' => [
            'Print and export clinic referral records and the monthly register',
            ['Dorm Manager', 'SSD Chief'],
        ],
        'rh.clinic-referrals.manage' => [
            'Maintain the "Referred by" name list for clinic referrals',
            ['MIS'],
        ],
    ];

    public function up(): void
    {
        // "SSD Chief" has so far only existed as a designation (SCM settings), not as an RBAC role.
        // Create it if absent so the concurrence permission has somewhere to live; assign it to the
        // SSD Chief under Access Control -> People.
        if (! DB::table('roles')->where('name', 'SSD Chief')->exists()) {
            DB::table('roles')->insert([
                'name' => 'SSD Chief', 'description' => 'Student Services Division Chief.',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        foreach ($this->permissions as $name => [$description, $roles]) {
            $id = DB::table('permissions')->where('name', $name)->value('id')
                ?? DB::table('permissions')->insertGetId([
                    'name' => $name, 'module' => 'ResidenceHall', 'description' => $description,
                    'created_at' => now(), 'updated_at' => now(),
                ]);

            foreach (array_merge($roles, ['Administrator']) as $roleName) {
                $roleId = DB::table('roles')->where('name', $roleName)->value('id');
                if (! $roleId) {
                    continue; // role absent in this environment
                }
                $exists = DB::table('permission_role')
                    ->where('permission_id', $id)->where('role_id', $roleId)->exists();
                if (! $exists) {
                    DB::table('permission_role')->insert(['permission_id' => $id, 'role_id' => $roleId]);
                }
            }
        }
    }

    public function down(): void
    {
        $ids = DB::table('permissions')->whereIn('name', array_keys($this->permissions))->pluck('id');
        DB::table('permission_role')->whereIn('permission_id', $ids)->delete();
        DB::table('permissions')->whereIn('id', $ids)->delete();
    }
};

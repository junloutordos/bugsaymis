<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * SWR-2026-0057 — permissions for the online Good Housekeeping Checklist.
 * Role assignments are only a starting point; adjust under Access Control (/admin/access).
 * rh.housekeeping.manage (existing) keeps working as submit + view.
 */
return new class extends Migration
{
    /** permission => [description, roles that get it] */
    private array $permissions = [
        'rh.housekeeping.submit' => [
            'Score rooms and submit the daily Good Housekeeping Checklist batch of your hall',
            ['Dorm Manager', 'Dorm Staff'],
        ],
        'rh.housekeeping.view' => [
            'View the Good Housekeeping Checklist records and weekly summary of your hall',
            ['Dorm Manager', 'Dorm Staff'],
        ],
        'rh.housekeeping.review' => [
            'Review, conform or return the daily Good Housekeeping Checklist batch (SSD Chief)',
            ['SSD Chief'],
        ],
        'rh.housekeeping.export' => [
            'Print the weekly Good Housekeeping Checklist (PSHS-00-F-RHU-05)',
            ['Dorm Manager', 'SSD Chief'],
        ],
    ];

    public function up(): void
    {
        foreach ([
            'Dorm Staff' => 'Residence Hall staff on duty.',
            'SSD Chief'  => 'Student Services Division Chief.',
        ] as $role => $description) {
            if (! DB::table('roles')->where('name', $role)->exists()) {
                DB::table('roles')->insert([
                    'name' => $role, 'description' => $description,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }

        foreach ($this->permissions as $name => [$description, $roles]) {
            $id = DB::table('permissions')->where('name', $name)->value('id')
                ?? DB::table('permissions')->insertGetId([
                    'name' => $name, 'module' => 'ResidenceHall', 'description' => $description,
                    'created_at' => now(), 'updated_at' => now(),
                ]);

            foreach (array_merge($roles, ['Administrator']) as $roleName) {
                $roleId = DB::table('roles')->where('name', $roleName)->value('id');
                if ($roleId && ! DB::table('permission_role')->where('role_id', $roleId)->where('permission_id', $id)->exists()) {
                    DB::table('permission_role')->insert(['role_id' => $roleId, 'permission_id' => $id]);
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

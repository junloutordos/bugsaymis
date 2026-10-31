<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * SWR-2026-0016 — permissions for Dorm Nightly Monitoring.
 * Role assignments are only a starting point; adjust under Access Control (/admin/access).
 */
return new class extends Migration
{
    /** permission => [description, roles that get it] */
    private array $permissions = [
        'rh.nightly.submit' => [
            'File the nightly Headcount, Study Time and Lights Off forms',
            ['Dorm Manager', 'Dorm Staff'],
        ],
        'rh.nightly.view' => [
            'View the nightly monitoring records of your hall',
            ['Dorm Manager', 'Dorm Staff'],
        ],
        'rh.nightly.correct' => [
            'Correct any nightly record of your hall until the SSD Chief has confirmed the night',
            ['Dorm Manager'],
        ],
        'rh.nightly.review' => [
            'Review and confirm the previous night\'s records (SSD Chief)',
            ['SSD Chief'],
        ],
        'rh.nightly.export' => [
            'Print the nightly record and the monthly register',
            ['Dorm Manager', 'SSD Chief'],
        ],
    ];

    public function up(): void
    {
        // Dorm staff have MIS accounts but no role of their own so far. Create it if absent;
        // assign it under Access Control -> People.
        foreach ([
            'Dorm Staff' => 'Residence Hall staff on nightly duty.',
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
                if (! $roleId) {
                    continue;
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

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * iHEAT permissions. Seeders are not run on deploy, so (like Hazard Pay) the rows
 * are created here. Roles that manage Hazard Pay get iheat.view + iheat.manage;
 * iheat.review is created for explicit delegation (committee members review
 * through their seat on the linked Hazard Allowance Committee).
 */
return new class extends Migration
{
    private array $permissions = [
        'iheat.view'   => ['View iHEAT cycles and consolidated results', 'hazard.manage'],
        'iheat.review' => ['Review iHEAT self-assessments without holding a committee seat', null],
        'iheat.manage' => ['Open and close iHEAT cycles, edit the rubric, run iHEAT reports', 'hazard.manage'],
    ];

    public function up(): void
    {
        foreach ($this->permissions as $name => [$description, $inheritsFrom]) {
            $id = DB::table('permissions')->where('name', $name)->value('id')
                ?? DB::table('permissions')->insertGetId([
                    'name' => $name, 'module' => 'HR', 'description' => $description,
                    'created_at' => now(), 'updated_at' => now(),
                ]);

            $sourceId = $inheritsFrom ? DB::table('permissions')->where('name', $inheritsFrom)->value('id') : null;
            if (! $sourceId) {
                continue;
            }

            foreach (DB::table('permission_role')->where('permission_id', $sourceId)->pluck('role_id') as $roleId) {
                if (! DB::table('permission_role')->where('permission_id', $id)->where('role_id', $roleId)->exists()) {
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

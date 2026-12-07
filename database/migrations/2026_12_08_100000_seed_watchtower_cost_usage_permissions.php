<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private array $permissions = [
        'atlas.watchtower.cost'  => 'View AWS cost analytics and estimated per-module cost in Atlas WatchTower',
        'atlas.watchtower.usage' => 'View per-user and per-module usage analytics and peak times in Atlas WatchTower',
    ];

    public function up(): void
    {
        $admin = DB::table('roles')->where('name', 'Administrator')->first();

        foreach ($this->permissions as $name => $description) {
            $id = DB::table('permissions')->where('name', $name)->value('id')
                ?? DB::table('permissions')->insertGetId([
                    'name'        => $name,
                    'module'      => 'Atlas',
                    'description' => $description,
                    'created_at'  => now(),
                    'updated_at'  => now(),
                ]);

            if ($admin && ! DB::table('permission_role')->where('permission_id', $id)->where('role_id', $admin->id)->exists()) {
                DB::table('permission_role')->insert(['permission_id' => $id, 'role_id' => $admin->id]);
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

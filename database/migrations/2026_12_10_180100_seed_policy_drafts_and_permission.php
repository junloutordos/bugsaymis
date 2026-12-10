<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private string $permission = 'policies.manage';

    public function up(): void
    {
        foreach (config('policies.documents') as $key => $meta) {
            if (DB::table('policy_documents')->where('key', $key)->exists()) {
                continue;
            }

            DB::table('policy_documents')->insert([
                'key' => $key,
                'title' => $meta['title'],
                'draft_body' => file_get_contents(resource_path("policies/{$key}.md")),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $id = DB::table('permissions')->where('name', $this->permission)->value('id')
            ?? DB::table('permissions')->insertGetId([
                'name' => $this->permission,
                'module' => 'Privacy',
                'description' => 'Edit and publish the Privacy Notice and Terms of Use, and see who has agreed',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

        $admin = DB::table('roles')->where('name', 'Administrator')->value('id');

        if ($admin && ! DB::table('permission_role')->where('permission_id', $id)->where('role_id', $admin)->exists()) {
            DB::table('permission_role')->insert(['permission_id' => $id, 'role_id' => $admin]);
        }
    }

    public function down(): void
    {
        $id = DB::table('permissions')->where('name', $this->permission)->value('id');
        DB::table('permission_role')->where('permission_id', $id)->delete();
        DB::table('permissions')->where('id', $id)->delete();
        DB::table('policy_documents')->delete();
    }
};

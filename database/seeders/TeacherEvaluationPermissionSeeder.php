<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;

/**
 * Student Evaluation of Teaching Performance permissions.
 *
 * NOTE: production never auto-seeds — run via ECS exec after deploy:
 *   php /var/www/artisan db:seed --class=Database\\Seeders\\TeacherEvaluationPermissionSeeder --force
 */
class TeacherEvaluationPermissionSeeder extends Seeder
{
    private const PERMISSIONS = [
        'cid.teacher-eval.manage' => 'Manage teacher evaluation periods, monitoring, results, moderation and release (CID)',
        'cid.teacher-eval.view-unit' => 'View released teacher evaluation results of teachers in own academic unit (AUH)',
        'cid.teacher-eval.view-own' => 'View own released teacher evaluation results (Faculty)',
        'cid.teacher-eval.plan' => 'Author and confirm improvement plans for teachers in own academic unit (AUH)',
        'cid.teacher-eval.view-filing' => 'View filed teacher evaluation packets (HR)',
    ];

    public function run(): void
    {
        foreach (self::PERMISSIONS as $name => $description) {
            Permission::firstOrCreate(['name' => $name], ['module' => 'CID', 'description' => $description]);
        }

        Role::firstOrCreate(['name' => 'CID Secretary']);

        $this->grant(['Administrator', 'CID Chief', 'CID Secretary'], ['cid.teacher-eval.manage', 'cid.teacher-eval.view-own']);
        $this->grant(['Administrator', 'CID Chief', 'AUH'], ['cid.teacher-eval.view-unit']);
        $this->grant(['Faculty', 'AUH'], ['cid.teacher-eval.view-own']);
        $this->grant(['Administrator', 'AUH', 'CID Chief'], ['cid.teacher-eval.plan']); // the Chief acts as AUH when a teacher has none
        $this->grant(['Administrator', 'HR', 'CID Chief', 'CID Secretary'], ['cid.teacher-eval.view-filing']);
    }

    private function grant(array $roleNames, array $permNames): void
    {
        $ids = Permission::whereIn('name', $permNames)->pluck('id')->all();
        foreach ($roleNames as $roleName) {
            Role::where('name', $roleName)->first()?->permissions()->syncWithoutDetaching($ids);
        }
    }
}

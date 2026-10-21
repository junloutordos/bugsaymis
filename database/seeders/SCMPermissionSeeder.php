<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;

/**
 * SCM Documents permissions. Prod never auto-seeds: run manually via ECS exec after deploy.
 * Advisers are scoped by section server-side (ScmAccess), so granting scm.packet.edit to the
 * Faculty role is safe. Missing roles are skipped; assign extra roles from the Roles UI.
 */
class SCMPermissionSeeder extends Seeder
{
    private const PERMISSIONS = [
        'scm.packet.view' => 'View own-section SCM packets',
        'scm.packet.view-all' => 'View every section\'s SCM packets (read-only review)',
        'scm.packet.edit' => 'Edit narratives of own-section SCM packets',
        'scm.packet.submit' => 'Submit own-section SCM packets',
        'scm.packet.check' => 'Check (coordinator review) submitted SCM packets',
        'scm.packet.lock' => 'Lock checked SCM packets',
        'scm.packet.release' => 'Release locked SCM packet grades to students (AtlasGo / student portal)',
        'scm.packet.unlock' => 'Unlock locked SCM packets (Administrator)',
        'scm.character.edit' => 'Enter character ratings for own section',
        'scm.config.manage' => 'Manage SCM subject groups, rules and signatories',
        'scm.guidance.context' => 'See guidance referral metadata (dates/status only, never contents) inside an SCM packet',
    ];

    private const ROLE_MAP = [
        'Faculty' => ['scm.packet.view', 'scm.packet.edit', 'scm.packet.submit', 'scm.character.edit', 'scm.guidance.context'],
        'Registrar' => ['scm.packet.view-all', 'scm.packet.check', 'scm.packet.release'],
        'CID Chief' => ['scm.packet.view-all', 'scm.packet.check', 'scm.packet.release'],
        'OCD' => ['scm.packet.view-all'],
        'Administrator' => ['scm.packet.view-all', 'scm.packet.check', 'scm.packet.lock', 'scm.packet.release', 'scm.packet.unlock', 'scm.config.manage', 'scm.guidance.context'],
    ];

    public function run(): void
    {
        $ids = [];
        foreach (self::PERMISSIONS as $name => $description) {
            $ids[$name] = Permission::updateOrCreate(
                ['name' => $name],
                ['module' => 'SCM', 'description' => $description],
            )->id;
        }

        foreach (self::ROLE_MAP as $roleName => $perms) {
            Role::where('name', $roleName)->first()
                ?->permissions()->syncWithoutDetaching(array_map(fn ($p) => $ids[$p], $perms));
        }
    }
}

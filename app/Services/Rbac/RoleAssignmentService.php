<?php

namespace App\Services\Rbac;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * The ONLY place that changes which roles a user holds.
 *
 * Every entry point (Create User, Edit User, the Access Control hub, the legacy
 * /admin/assign-roles screen) goes through here so the rules and the audit trail
 * cannot drift apart:
 *   - the role_user pivot is the source of truth (one transaction),
 *   - granting/revoking Administrator needs an Administrator actor,
 *   - the last active Administrator can never be removed,
 *   - every change is written to the audit log with before/after,
 *   - the legacy users.role_id CSV is mirrored for the blue/green window only.
 */
class RoleAssignmentService
{
    public const ADMIN_ROLE = 'Administrator';

    /**
     * Replace $target's roles with $roleIds.
     *
     * @param  array<int,int|string>  $roleIds
     * @return array{added: array<int,string>, removed: array<int,string>, roles: array<int,string>}
     *
     * @throws ValidationException
     */
    public function sync(User $target, array $roleIds, ?User $actor = null, string $source = 'admin'): array
    {
        $roleIds = collect($roleIds)->map(fn ($id) => (int) $id)->filter()->unique()->values();

        $result = DB::transaction(function () use ($target, $roleIds, $actor, $source) {
            // Serialise concurrent role edits on the same account.
            User::whereKey($target->id)->lockForUpdate()->first();

            $known = Role::whereIn('id', $roleIds)->get()->keyBy('id');
            if ($known->count() !== $roleIds->count()) {
                throw ValidationException::withMessages(['role_ids' => 'One or more selected roles no longer exist.']);
            }

            $before = $target->roles()->get()->keyBy('id');
            $added   = $known->diffKeys($before);
            $removed = $before->diffKeys($known);

            $this->guardAdministrator($target, $added, $removed, $actor);

            if ($added->isEmpty() && $removed->isEmpty()) {
                return ['added' => [], 'removed' => [], 'roles' => $before->pluck('name')->sort()->values()->all(), 'changed' => false];
            }

            $target->roles()->sync($roleIds->all());

            // Legacy CSV mirror — read paths no longer use it; kept only so the old
            // (blue) code still resolves roles while a deploy is mid-flight.
            $target->forceFill(['role_id' => $this->legacyRoleIdValue($known)])->save();

            AuditLogger::log([
                'user_id'        => $actor?->id ?? \Illuminate\Support\Facades\Auth::id(),
                'action'         => 'rbac.roles_changed',
                'auditable_type' => User::class,
                'auditable_id'   => $target->id,
                'old_values'     => ['roles' => $before->pluck('name')->sort()->values()->all()],
                'new_values'     => [
                    'roles'  => $known->pluck('name')->sort()->values()->all(),
                    'added'  => $added->pluck('name')->values()->all(),
                    'removed'=> $removed->pluck('name')->values()->all(),
                    'source' => $source,
                    'target' => $target->name,
                ],
            ]);

            return [
                'added'   => $added->pluck('name')->values()->all(),
                'removed' => $removed->pluck('name')->values()->all(),
                'roles'   => $known->pluck('name')->sort()->values()->all(),
                'changed' => true,
            ];
        });

        $target->unsetRelation('roles');
        $target->clearPermissionCache();

        unset($result['changed']);

        return $result;
    }

    /** Add roles without touching the others (e.g. committee/HRMPSB tooling). */
    public function grant(User $target, array $roleIds, ?User $actor = null, string $source = 'admin'): array
    {
        $current = $target->roles()->pluck('roles.id')->all();

        return $this->sync($target, array_merge($current, $roleIds), $actor, $source);
    }

    /**
     * Value for the legacy users.role_id column. Production/dev store a comma
     * separated list (TEXT). Some schemas (fresh test DBs) still have the original
     * numeric column, where a CSV would be rejected — fall back to the primary role.
     */
    private function legacyRoleIdValue(Collection $roles): string|int|null
    {
        if ($roles->isEmpty()) {
            return null;
        }

        $numeric = in_array(strtolower(Schema::getColumnType('users', 'role_id')), ['bigint', 'integer', 'int', 'smallint', 'tinyint', 'mediumint'], true);

        if (! $numeric) {
            return $roles->keys()->implode(',');
        }

        $priority = array_flip((array) config('rbac.role_priority', []));

        return $roles->sortBy(fn ($r) => sprintf('%05d|%s', $priority[$r->name] ?? 9999, mb_strtolower($r->name)))->first()->id;
    }

    // ─── Rules ──────────────────────────────────────────────────────────────

    private function guardAdministrator(User $target, Collection $added, Collection $removed, ?User $actor): void
    {
        $touchesAdmin = $added->contains('name', self::ADMIN_ROLE) || $removed->contains('name', self::ADMIN_ROLE);
        if (! $touchesAdmin) {
            return;
        }

        if ($actor && ! $actor->isSuperAdmin()) {
            throw ValidationException::withMessages([
                'role_ids' => 'Only an Administrator can grant or revoke the Administrator role.',
            ]);
        }

        if ($removed->contains('name', self::ADMIN_ROLE)) {
            $adminRole = Role::where('name', self::ADMIN_ROLE)->first();
            $otherActiveAdmins = $adminRole
                ? $adminRole->users()
                    ->where('users.id', '<>', $target->id)
                    ->where('users.status', '<>', 'inactive')
                    ->count()
                : 0;

            if ($otherActiveAdmins === 0) {
                throw ValidationException::withMessages([
                    'role_ids' => 'At least one active Administrator must remain. Assign Administrator to someone else first.',
                ]);
            }
        }
    }

    // ─── Guidance for the Create/Edit User "Roles & Access" step ────────────

    /**
     * Roles worth pre-selecting for a new account, with the reason shown to the
     * admin. Suggestions only — nothing is applied without the admin confirming.
     * Division Chief is deliberately NOT inferred from divisions.division_chief_id:
     * the role and the org-structure assignment are independent.
     *
     * @return array<int,array{role_id:int,name:string,reason:string}>
     */
    public function suggestionsFor(array $profile): array
    {
        $names = [];
        $category = (string) ($profile['emp_category'] ?? '');

        if (str_contains($category, 'Teaching') && ! str_contains($category, 'Non')) {
            $names['Faculty'] = 'Teaching staff';
        } elseif ($category !== '') {
            $names['Staff'] = 'Non-teaching personnel';
        }

        $roles = Role::whereIn('name', array_keys($names))->get(['id', 'name']);

        return $roles->map(fn ($r) => [
            'role_id' => $r->id,
            'name'    => $r->name,
            'reason'  => $names[$r->name].' ('.$category.')',
        ])->values()->all();
    }

    /**
     * What the chosen combination of roles would grant, with the role(s) that
     * grant each permission — powers the live preview and the user drawer.
     *
     * @param  array<int,int|string>  $roleIds
     * @return array{count:int, is_admin:bool, modules: array<int,array{module:string, permissions: array<int,array{name:string,description:?string,via:array<int,string>}>}>, warnings: array<int,string>}
     */
    public function preview(array $roleIds): array
    {
        $roles = Role::with('permissions:id,name,module,description')->whereIn('id', $roleIds)->get();
        $isAdmin = $roles->contains('name', self::ADMIN_ROLE);

        $perms = collect();
        if ($isAdmin) {
            $perms = Permission::orderBy('module')->orderBy('name')->get(['id', 'name', 'module', 'description'])
                ->map(fn ($p) => ['p' => $p, 'via' => [self::ADMIN_ROLE]]);
        } else {
            foreach ($roles as $role) {
                foreach ($role->permissions as $p) {
                    $perms->push(['p' => $p, 'via' => [$role->name]]);
                }
            }
            $perms = $perms->groupBy(fn ($row) => $row['p']->id)->map(fn ($rows) => [
                'p'   => $rows->first()['p'],
                'via' => $rows->pluck('via')->flatten()->unique()->values()->all(),
            ]);
        }

        $modules = $perms->groupBy(fn ($row) => $row['p']->module ?: 'General')
            ->map(fn ($rows, $module) => [
                'module'      => $module,
                'permissions' => $rows->map(fn ($row) => [
                    'name'        => $row['p']->name,
                    'description' => $row['p']->description,
                    'via'         => $row['via'],
                ])->sortBy('name')->values()->all(),
            ])->sortBy('module')->values()->all();

        return [
            'count'    => $perms->count(),
            'is_admin' => $isAdmin,
            'modules'  => $modules,
            'warnings' => $this->warningsFor($roles),
        ];
    }

    /** @return array<int,string> */
    private function warningsFor(Collection $roles): array
    {
        $names = $roles->pluck('name');
        $warnings = [];

        if ($names->contains(self::ADMIN_ROLE)) {
            $warnings[] = 'Administrator bypasses every permission check and can change other people\'s access. Grant sparingly.';
        }
        if ($names->intersect(['Student', 'Parent'])->isNotEmpty() && $names->diff(['Student', 'Parent'])->isNotEmpty()) {
            $warnings[] = 'Student/Parent accounts are mobile-app accounts — combining them with employee roles is unusual.';
        }
        if ($names->contains('Payroll Officer') && $names->contains('HR') && ! $names->contains(self::ADMIN_ROLE)) {
            $warnings[] = 'HR and Payroll Officer together lets one person both edit employee records and run payroll (separation of duties).';
        }

        return $warnings;
    }
}

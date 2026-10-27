<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AccessDelegation;
use App\Models\AuditLog;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Access Control hub (/admin/access): Users · Roles · Roles × Permissions matrix ·
 * Access simulator · Audit. Everything here sits behind `permission:roles.assign`.
 * Role assignment itself lives in RoleAssignmentService; this controller owns the
 * matrix, the simulator and the audit feed.
 */
class AccessControlController extends Controller
{
    private const TABS = ['users', 'roles', 'matrix', 'delegations', 'simulator', 'audit'];

    public function index(Request $request): Response
    {
        $tab = in_array($request->query('tab'), self::TABS, true) ? $request->query('tab') : 'users';

        return Inertia::render('Admin/Access/Index', [
            'tab'   => $tab,
            'stats' => [
                'users'       => User::employees()->where('status', '<>', 'inactive')->count(),
                'roles'       => Role::count(),
                'permissions' => Permission::count(),
                'noRole'      => User::employees()->where('status', '<>', 'inactive')->doesntHave('roles')->count(),
                'admins'      => User::whereHas('roles', fn ($q) => $q->where('name', 'Administrator'))->where('status', '<>', 'inactive')->count(),
                'delegations' => AccessDelegation::inForce()->count(),
            ],
            'selfService' => array_values((array) config('rbac.self_service', [])),
            'canDelegate' => (bool) $request->user()->isSuperAdmin(),
            'delegationModules' => collect(AccessDelegation::MODULES)->map(fn ($label, $key) => ['key' => $key, 'label' => $label])->values()->all(),
        ]);
    }

    /**
     * GET /admin/rbac/matrix
     * Compact grant matrix: roles, permissions and a { roleId: [permissionId, …] } map.
     */
    public function matrix(): JsonResponse
    {
        $roles = Role::withCount('users')->orderBy('name')->get(['id', 'name', 'description']);
        $permissions = Permission::orderBy('module')->orderBy('name')->get(['id', 'name', 'module', 'description']);

        $grants = DB::table('permission_role')->get(['role_id', 'permission_id'])
            ->groupBy('role_id')
            ->map(fn ($rows) => $rows->pluck('permission_id')->map(fn ($i) => (int) $i)->values())
            ->all();

        return response()->json([
            'roles'       => $roles,
            'permissions' => $permissions,
            'grants'      => (object) $grants,
            'selfService' => array_values((array) config('rbac.self_service', [])),
        ]);
    }

    /**
     * PUT /admin/rbac/matrix
     * Apply a batch of grant changes atomically.
     * Body: { "changes": [ { "role_id": 3, "add": [1,2], "remove": [9] }, … ] }
     */
    public function saveMatrix(Request $request): JsonResponse
    {
        $data = $request->validate([
            'changes'              => 'required|array|min:1|max:200',
            'changes.*.role_id'    => 'required|integer|exists:roles,id',
            'changes.*.add'        => 'nullable|array',
            'changes.*.add.*'      => 'integer|exists:permissions,id',
            'changes.*.remove'     => 'nullable|array',
            'changes.*.remove.*'   => 'integer|exists:permissions,id',
        ]);

        $summary = DB::transaction(function () use ($data) {
            $summary = [];
            foreach ($data['changes'] as $change) {
                $role = Role::findOrFail($change['role_id']);

                if ($role->name === 'Administrator') {
                    throw ValidationException::withMessages([
                        'changes' => 'Administrator bypasses every permission check — its grants are not editable.',
                    ]);
                }

                $add    = collect($change['add'] ?? [])->map(fn ($i) => (int) $i)->unique();
                $remove = collect($change['remove'] ?? [])->map(fn ($i) => (int) $i)->unique()->diff($add);

                $current = $role->permissions()->pluck('permissions.id');
                $toAttach = $add->diff($current);
                $toDetach = $remove->intersect($current);

                if ($toAttach->isEmpty() && $toDetach->isEmpty()) {
                    continue;
                }

                $role->permissions()->attach($toAttach->all());
                $role->permissions()->detach($toDetach->all());

                $names = Permission::whereIn('id', $toAttach->merge($toDetach))->pluck('name', 'id');

                AuditLogger::log([
                    'action'         => 'rbac.role_permissions_changed',
                    'auditable_type' => Role::class,
                    'auditable_id'   => $role->id,
                    'old_values'     => ['removed' => $toDetach->map(fn ($i) => $names[$i] ?? $i)->values()->all()],
                    'new_values'     => [
                        'role'  => $role->name,
                        'added' => $toAttach->map(fn ($i) => $names[$i] ?? $i)->values()->all(),
                        'removed' => $toDetach->map(fn ($i) => $names[$i] ?? $i)->values()->all(),
                    ],
                ]);

                $summary[] = ['role' => $role->name, 'added' => $toAttach->count(), 'removed' => $toDetach->count()];
            }

            return $summary;
        });

        return response()->json(['message' => 'Permissions updated.', 'summary' => $summary]);
    }

    /**
     * POST /admin/rbac/simulate
     * "Can this person do X, and why?" — mirrors User::hasPermission() exactly.
     * Body: { "user_id": 12, "permission": "facilities.dc-approve" }
     */
    public function simulate(Request $request): JsonResponse
    {
        $data = $request->validate([
            'user_id'    => 'required|integer|exists:users,id',
            'permission' => 'required|string|max:150',
        ]);

        $user = User::with('roles:id,name')->findOrFail($data['user_id']);
        $permission = $data['permission'];
        $known = Permission::where('name', $permission)->exists();

        $viaRoles = Role::whereIn('id', $user->roles->pluck('id'))
            ->whereHas('permissions', fn ($q) => $q->where('name', $permission))
            ->pluck('name')->values()->all();

        $isAdmin = $user->isSuperAdmin();
        $selfService = $user->isSelfServiceEligible() && in_array($permission, (array) config('rbac.self_service', []), true);
        $allowed = $isAdmin || $selfService || ! empty($viaRoles);

        $reason = match (true) {
            $isAdmin      => 'Holds the Administrator role, which bypasses every permission check.',
            ! empty($viaRoles) => 'Granted by: '.implode(', ', $viaRoles).'.',
            $selfService  => 'Self-service baseline — every active employee can file and view their own requests.',
            ! $known      => 'This permission does not exist in the catalog.',
            default       => 'None of the user\'s roles grant this permission.',
        };

        // Which roles COULD grant it — helps answer "what do I need to assign?"
        $grantableBy = $allowed ? [] : Role::whereHas('permissions', fn ($q) => $q->where('name', $permission))->orderBy('name')->pluck('name')->all();

        return response()->json([
            'allowed'      => $allowed,
            'reason'       => $reason,
            'via'          => $isAdmin ? ['Administrator'] : $viaRoles,
            'self_service' => $selfService && empty($viaRoles) && ! $isAdmin,
            'roles'        => $user->roles->pluck('name')->sort()->values()->all(),
            'grantable_by' => $grantableBy,
            'known'        => $known,
            'delegations'  => $this->delegationsFor($user),
        ]);
    }

    /**
     * Delegations in force for $user — who they cover and who covers them. These are
     * DATA scope (whose records they may work on), not permissions, so they never change
     * `allowed`; the simulator shows them alongside so the picture is complete.
     *
     * @return array{covers: array<int,array<string,mixed>>, covered_by: array<int,array<string,mixed>>}
     */
    private function delegationsFor(User $user): array
    {
        $shape = fn (AccessDelegation $d, string $other) => [
            'id'      => $d->id,
            'person'  => $d->{$other}?->name,
            'modules' => collect((array) $d->modules)->map(fn ($m) => AccessDelegation::MODULES[$m] ?? $m)->values()->all(),
            'ends_on' => $d->ends_on?->toDateString(),
        ];

        return [
            'covers' => AccessDelegation::inForce()->where('delegate_id', $user->id)->with('delegator:id,name')->get()
                ->map(fn ($d) => $shape($d, 'delegator'))->values()->all(),
            'covered_by' => AccessDelegation::inForce()->where('delegator_id', $user->id)->with('delegate:id,name')->get()
                ->map(fn ($d) => $shape($d, 'delegate'))->values()->all(),
        ];
    }

    /**
     * GET /admin/rbac/audit
     * Role / permission change history. ?q= searches actor, subject and details.
     */
    public function audit(Request $request): JsonResponse
    {
        $query = AuditLog::with('user:id,name')
            ->where('action', 'like', 'rbac.%')
            ->latest('id');

        if ($request->filled('action')) {
            $query->where('action', $request->query('action'));
        }

        if ($q = trim((string) $request->query('q', ''))) {
            $query->where(function ($w) use ($q) {
                $w->whereHas('user', fn ($u) => $u->where('name', 'like', "%{$q}%"))
                  ->orWhere('new_values', 'like', "%{$q}%")
                  ->orWhere('old_values', 'like', "%{$q}%");
            });
        }

        $page = $query->paginate(min((int) $request->query('per_page', 25), 100));

        $page->getCollection()->transform(fn (AuditLog $log) => [
            'id'         => $log->id,
            'action'     => $log->action,
            'actor'      => $log->user?->name ?? 'System',
            'subject'    => $log->new_values['target'] ?? $log->new_values['role'] ?? null,
            'old'        => $log->old_values,
            'new'        => $log->new_values,
            'created_at' => $log->created_at?->toIso8601String(),
        ]);

        return response()->json($page);
    }
}

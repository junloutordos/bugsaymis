<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Role;
use App\Models\User;
use App\Services\Rbac\RoleAssignmentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class UserRoleController extends Controller
{
    /**
     * GET /admin/rbac/users
     * Paginated user list with their assigned roles.
     * Supports ?search=, ?role=, ?per_page=
     */
    public function index(Request $request): JsonResponse
    {
        $query = User::with('roles:id,name')
            ->select('id', 'name', 'email', 'position', 'status', 'profile_picture', 'emp_category');

        // Employees by default — mobile-app Student/Parent accounts are hidden unless asked for.
        if ($request->query('scope') !== 'all') {
            $query->employees();
        }

        if ($request->boolean('no_role')) {
            $query->doesntHave('roles');
        }

        if ($status = $request->query('status')) {
            $query->where('status', $status === 'inactive' ? '=' : '<>', 'inactive');
        }

        if ($search = $request->query('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('email', 'like', "%{$search}%")
                  ->orWhere('position', 'like', "%{$search}%");
            });
        }

        if ($roleName = $request->query('role')) {
            $query->whereHas('roles', fn ($q) => $q->where('name', $roleName));
        }

        $perPage = min((int) $request->query('per_page', 20), 100);

        $users = $query->orderBy('name')->paginate($perPage);

        return response()->json($users);
    }

    /**
     * GET /admin/rbac/users/{user}
     * Single user with their full role list.
     */
    public function show(User $user): JsonResponse
    {
        $user->load('roles:id,name,description');

        return response()->json([
            'id'       => $user->id,
            'name'     => $user->name,
            'email'    => $user->email,
            'position' => $user->position,
            'status'   => $user->status,
            'roles'    => $user->roles,
        ]);
    }

    /**
     * PUT /admin/rbac/users/{user}/roles
     * Replace the user's entire role set. Body: { "role_ids": [2, 5] }
     *
     * Delegates to RoleAssignmentService (transaction, Administrator guards,
     * last-admin protection, audit trail, permission-cache bust).
     */
    public function sync(Request $request, User $user, RoleAssignmentService $service): JsonResponse
    {
        $data = $request->validate([
            'role_ids'   => 'present|array',
            'role_ids.*' => 'integer|exists:roles,id',
        ]);

        $result = $service->sync($user, $data['role_ids'], $request->user(), 'access-hub');

        $user->load('roles:id,name');

        return response()->json([
            'message' => 'Roles updated.',
            'roles'   => $user->roles,
            'changes' => $result,
        ]);
    }

    /**
     * POST /admin/rbac/roles-preview
     * Effective permissions (with the granting role) + warnings for a role
     * combination, and suggested defaults for a profile. Read-only.
     * Body: { "role_ids": [..], "emp_category": "..." }
     */
    public function preview(Request $request, RoleAssignmentService $service): JsonResponse
    {
        $data = $request->validate([
            'role_ids'     => 'nullable|array',
            'role_ids.*'   => 'integer',
            'emp_category' => 'nullable|string|max:60',
        ]);

        return response()->json($service->preview($data['role_ids'] ?? []) + [
            'suggestions' => $service->suggestionsFor(['emp_category' => $data['emp_category'] ?? null]),
        ]);
    }

    /**
     * GET /admin/rbac/roles-list
     * Flat list of all roles for dropdown usage.
     */
    public function rolesList(): JsonResponse
    {
        $roles = Role::with(['permissions' => fn ($q) => $q->select('permissions.id', 'permissions.name', 'permissions.module', 'permissions.description')])
            ->orderBy('name')
            ->get(['id', 'name', 'description']);

        return response()->json($roles);
    }
}

<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Atlas\DynaAccessOverride;
use App\Models\Atlas\DynaSetting;
use App\Models\Atlas\DynaUserSetting;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Atlas\Dyna\DynaAccess;
use App\Services\Atlas\Dyna\DynaUsageReport;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/** Administrator-only management of who may use Dyna (routes carry role:Administrator). */
class DynaAccessController extends Controller
{
    public function __construct(private readonly DynaAccess $access) {}

    public function index(DynaUsageReport $usage)
    {
        $users = User::employees()
            ->where('status', '<>', 'inactive')
            ->with(['roles.permissions', 'division:id,division_name'])
            ->orderBy('name')
            ->get();

        $decisions = $this->access->decideMany($users);
        $ids = $users->pluck('id')->all();
        $overrides = DynaAccessOverride::whereIn('user_id', $ids)->get()->keyBy('user_id');
        $settings = DynaUserSetting::whereIn('user_id', $ids)->get()->keyBy('user_id');
        $usageByUser = $usage->forUsers($ids);

        $employees = $users->map(function (User $u) use ($decisions, $overrides, $settings, $usageByUser) {
            $o = $overrides->get($u->id);
            $s = $settings->get($u->id);

            return [
                'id' => $u->id,
                'name' => $u->name,
                'email' => $u->email,
                'division' => $u->division?->division_name,
                'roles' => $u->roles->pluck('name')->values(),
                'access' => ['allowed' => $decisions[$u->id]->allowed, 'reason' => $decisions[$u->id]->reason],
                'override' => $o ? [
                    'mode' => $o->mode,
                    'note' => $o->note,
                    'expires_at' => $o->expires_at?->toDateString(),
                    'active' => $o->isActive(),
                ] : null,
                'settings' => [
                    'daily_cap' => $s?->daily_cap,
                    'voice_enabled' => $s?->voice_enabled,
                    'voice_id' => $s?->voice_id,
                    'confirm_mode' => $s?->confirm_mode ?? 'tap',
                ],
                'usage' => $usageByUser[$u->id] ?? ['today' => 0, 'week' => 0],
            ];
        })->values();

        $permissionId = Permission::where('name', 'atlas.dyna.access')->value('id');
        $grantedRoleIds = $permissionId
            ? \DB::table('permission_role')->where('permission_id', $permissionId)->pluck('role_id')->all()
            : [];

        return Inertia::render('Atlas/DynaAccess', [
            'employees' => $employees,
            'roles' => Role::orderBy('name')->get(['id', 'name'])
                ->map(fn ($r) => ['id' => $r->id, 'name' => $r->name, 'granted' => in_array($r->id, $grantedRoleIds, true)])
                ->values(),
            'settings' => [
                'enabled' => (bool) DynaSetting::get('enabled', true),
                'default_daily_cap' => (int) DynaSetting::get('default_daily_cap', 30),
                'default_voice_enabled' => (bool) DynaSetting::get('default_voice_enabled', false),
                'voice_max_session_minutes' => (int) DynaSetting::get('voice_max_session_minutes', config('dyna.realtime.max_session_minutes', 30)),
                'default_voice_id' => (string) DynaSetting::get('default_voice_id', config('dyna.default_voice')),
            ],
            'voices' => config('dyna.voices'),
            'stats' => [
                'allowed' => $employees->where('access.allowed', true)->count(),
                'employees' => $employees->count(),
                'questions_7d' => $employees->sum('usage.week'),
            ],
        ]);
    }

    public function setAccess(Request $request, int $user)
    {
        $target = $this->employeeOrFail($user);
        $data = $request->validate($this->accessRules());

        $this->applyAccess($request->user(), $target, $data);

        return back()->with('success', 'Dyna access updated.');
    }

    public function bulkAccess(Request $request)
    {
        $data = $request->validate($this->accessRules() + [
            'user_ids' => ['required', 'array', 'min:1', 'max:300'],
            'user_ids.*' => ['integer'],
        ]);

        $targets = User::employees()->where('status', '<>', 'inactive')->whereIn('id', $data['user_ids'])->get();
        foreach ($targets as $target) {
            $this->applyAccess($request->user(), $target, $data);
        }

        return back()->with('success', "Dyna access updated for {$targets->count()} employee(s).");
    }

    public function updateSettings(Request $request, int $user)
    {
        $target = $this->employeeOrFail($user);
        $data = $request->validate([
            'daily_cap' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:1000'],
            'voice_enabled' => ['sometimes', 'nullable', 'boolean'],
            'voice_id' => ['sometimes', 'nullable', Rule::in(array_keys(config('dyna.voices')))],
            'confirm_mode' => ['sometimes', Rule::in(['tap', 'voice', 'auto'])],
        ]);

        $setting = DynaUserSetting::firstOrNew(['user_id' => $target->id]);
        $old = $setting->only(['daily_cap', 'voice_enabled', 'voice_id', 'confirm_mode']);
        if (array_key_exists('voice_id', $data) && ! $data['voice_id']) {
            $data['voice_id'] = null; // an empty choice means "use the default"
        }
        $setting->fill($data)->save();

        $this->audit($request->user(), 'dyna.access.settings', $target, $old, $setting->only(['daily_cap', 'voice_enabled', 'voice_id', 'confirm_mode']));

        return back()->with('success', 'Limits saved.');
    }

    public function updateGlobal(Request $request)
    {
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'default_daily_cap' => ['required', 'integer', 'min:0', 'max:1000'],
            'default_voice_enabled' => ['required', 'boolean'],
            'voice_max_session_minutes' => ['sometimes', 'integer', 'min:1', 'max:60'],
            'default_voice_id' => ['sometimes', Rule::in(array_keys(config('dyna.voices')))],
        ]);

        $old = [
            'enabled' => (bool) DynaSetting::get('enabled', true),
            'default_daily_cap' => (int) DynaSetting::get('default_daily_cap', 30),
            'default_voice_enabled' => (bool) DynaSetting::get('default_voice_enabled', false),
            'voice_max_session_minutes' => (int) DynaSetting::get('voice_max_session_minutes', config('dyna.realtime.max_session_minutes', 30)),
            'default_voice_id' => (string) DynaSetting::get('default_voice_id', config('dyna.default_voice')),
        ];
        foreach ($data as $key => $value) {
            DynaSetting::put($key, $value);
        }

        AuditLogger::log([
            'user_id' => $request->user()->id,
            'action' => 'dyna.access.switch',
            'old_values' => $old,
            'new_values' => $data,
        ]);

        return back()->with('success', 'Dyna settings saved.');
    }

    public function toggleRole(Request $request, Role $role)
    {
        $data = $request->validate(['granted' => ['required', 'boolean']]);

        $permission = Permission::firstOrCreate(
            ['name' => 'atlas.dyna.access'],
            ['module' => 'Atlas', 'description' => 'Use the Dyna AI assistant'],
        );

        if ($data['granted']) {
            $role->permissions()->syncWithoutDetaching([$permission->id]);
        } else {
            $role->permissions()->detach($permission->id);
        }

        AuditLogger::log([
            'user_id' => $request->user()->id,
            'action' => $data['granted'] ? 'dyna.access.role_granted' : 'dyna.access.role_revoked',
            'auditable_type' => Role::class,
            'auditable_id' => $role->id,
            'new_values' => ['role' => $role->name],
        ]);

        return back()->with('success', $data['granted'] ? "Dyna enabled for {$role->name}." : "Dyna removed from {$role->name}.");
    }

    private function accessRules(): array
    {
        return [
            'mode' => ['required', Rule::in(['allow', 'deny', 'clear'])],
            'expires_at' => ['nullable', 'date', 'after:today'],
            'note' => ['nullable', 'string', 'max:255'],
        ];
    }

    private function applyAccess(User $admin, User $target, array $data): void
    {
        if ($data['mode'] === 'clear') {
            DynaAccessOverride::where('user_id', $target->id)->delete();
            $this->audit($admin, 'dyna.access.cleared', $target);

            return;
        }

        DynaAccessOverride::updateOrCreate(
            ['user_id' => $target->id],
            [
                'mode' => $data['mode'],
                // "Until Nov 20" means through the end of Nov 20 (campus time), not midnight as it begins.
                'expires_at' => isset($data['expires_at']) ? \Illuminate\Support\Carbon::parse($data['expires_at'], 'Asia/Manila')->endOfDay() : null,
                'note' => $data['note'] ?? null,
                'granted_by' => $admin->id,
            ],
        );

        $this->audit($admin, $data['mode'] === 'allow' ? 'dyna.access.granted' : 'dyna.access.denied', $target, null, [
            'expires_at' => $data['expires_at'] ?? null,
            'note' => $data['note'] ?? null,
        ]);
    }

    /** Only active employee accounts can be managed; students/parents/inactive are a 404. */
    private function employeeOrFail(int $id): User
    {
        return User::employees()->where('status', '<>', 'inactive')->findOrFail($id);
    }

    private function audit(User $admin, string $action, User $target, ?array $old = null, ?array $new = null): void
    {
        AuditLogger::log([
            'user_id' => $admin->id,
            'action' => $action,
            'auditable_type' => User::class,
            'auditable_id' => $target->id,
            'old_values' => $old,
            'new_values' => ($new ?? []) + ['target' => $target->name],
        ]);
    }
}

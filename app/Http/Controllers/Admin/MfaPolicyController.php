<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\MfaPolicyRow;
use App\Models\User;
use App\Services\Mfa\MfaPolicy;
use App\Services\Mfa\MfaReminderService;
use App\Services\Mfa\MfaResetService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class MfaPolicyController extends Controller
{
    public function __construct(private MfaPolicy $policy) {}

    public function index(Request $request): Response
    {
        $viewer = $request->user();
        $row = MfaPolicyRow::query()->first();
        $employees = fn () => User::employees()->where('status', '<>', 'inactive');
        $exemptQuery = fn () => $employees()->whereNull('two_factor_confirmed_at')->whereDate('mfa_exempt_until', '>=', today());

        $enrolled = $employees()->whereNotNull('two_factor_confirmed_at')->count();
        $total = $employees()->count();

        return Inertia::render('Admin/MfaPolicy', [
            'policy' => [
                'state' => $this->policy->state(),
                'enforceAt' => $this->policy->enforceAt()?->toIso8601String(),
                'enforceAtLocal' => $row?->enforce_at?->timezone(config('app.timezone'))->format('Y-m-d\TH:i'),
                'daysLeft' => $this->policy->daysUntilEnforcement(),
                'updatedBy' => $row?->updated_by ? User::whereKey($row->updated_by)->value('name') : null,
            ],
            'counts' => [
                'employees' => $total,
                'enrolled' => $enrolled,
                'exempt' => $exemptQuery()->count(),
                'notEnrolled' => $total - $enrolled,
                'withPasskey' => \App\Models\MfaPasskey::whereIn('user_id', $employees()->pluck('id'))->distinct()->count('user_id'),
            ],
            'passkeysEnabled' => (bool) config('mfa.passkeys.enabled'),
            'exemptions' => $exemptQuery()->orderBy('mfa_exempt_until')->limit(200)->get()->map(fn (User $u) => [
                'user' => ['id' => $u->id, 'name' => $u->name, 'email' => $u->email],
                'until' => $u->mfa_exempt_until->toDateString(),
                'reason' => $u->mfa_exempt_reason,
                'by' => $u->mfa_exempt_by ? User::whereKey($u->mfa_exempt_by)->value('name') : null,
            ])->values(),
            'canManage' => $viewer->hasPermission('mfa.policy.manage'),
            'canReset' => $viewer->hasPermission('users.mfa.reset'),
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate(['enforce_at' => ['nullable', 'date'], 'confirm_immediate' => ['sometimes', 'boolean']]);

        $at = isset($data['enforce_at']) ? Carbon::parse($data['enforce_at'], config('app.timezone')) : null;

        if ($at && $at->isPast() && ! ($data['confirm_immediate'] ?? false)) {
            throw ValidationException::withMessages(['enforce_at' => 'That date has already passed, so two-step sign-in would be required immediately. Confirm to continue.']);
        }

        $this->policy->setEnforceAt($at, $request->user());

        return response()->json([
            'state' => $this->policy->state(),
            'enforceAt' => $this->policy->enforceAt()?->toIso8601String(),
            'daysLeft' => $this->policy->daysUntilEnforcement(),
        ]);
    }

    /** Find employees to exempt or reset. */
    public function users(Request $request): JsonResponse
    {
        $term = trim((string) $request->query('search', ''));

        $users = User::employees()->where('status', '<>', 'inactive')
            ->when($term !== '', fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', "%{$term}%")->orWhere('email', 'like', "%{$term}%")))
            ->with('roles:id,name')
            ->orderBy('name')->limit(10)->get();

        return response()->json(['users' => $users->map(fn (User $u) => [
            'id' => $u->id,
            'name' => $u->name,
            'email' => $u->email,
            'enrolled' => $u->hasMfaEnabled(),
            'exempt' => $this->policy->isExempt($u),
            'can_exempt' => $this->policy->canBeExempted($u),
        ])->values()]);
    }

    public function exempt(Request $request): JsonResponse
    {
        $data = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'reason' => ['required', 'string', 'max:255'],
            'until' => ['nullable', 'date', 'after:today'],
        ]);

        $this->policy->grantExemption(
            User::findOrFail($data['user_id']),
            $data['reason'],
            isset($data['until']) ? Carbon::parse($data['until']) : null,
            $request->user(),
        );

        return response()->json(['ok' => true]);
    }

    public function destroyExemption(Request $request, User $user): JsonResponse
    {
        $this->policy->revokeExemption($user, $request->user());

        return response()->json(['ok' => true]);
    }

    public function reset(Request $request, MfaResetService $resets): JsonResponse
    {
        $data = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'reason' => ['required', 'string', 'min:10', 'max:255'],
        ]);

        $target = User::findOrFail($data['user_id']);

        if ($target->is($request->user())) {
            throw ValidationException::withMessages(['user_id' => 'You cannot reset your own two-step sign-in here. Ask another administrator, or use the server break-glass command.']);
        }
        if (! $target->hasMfaEnabled()) {
            throw ValidationException::withMessages(['user_id' => 'This person has not set up two-step sign-in, so there is nothing to reset.']);
        }

        $resets->reset($target, $data['reason'], $request->user());

        return response()->json(['ok' => true]);
    }

    public function remind(Request $request, MfaReminderService $reminders): JsonResponse
    {
        $data = $request->validate([
            'all' => ['sometimes', 'boolean'],
            'user_ids' => ['required_without:all', 'array', 'max:500'],
            'user_ids.*' => ['integer'],
        ]);

        return response()->json($reminders->send(($data['all'] ?? false) ? null : $data['user_ids'], $request->user()));
    }
}

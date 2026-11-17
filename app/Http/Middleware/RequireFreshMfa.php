<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\Impersonation\ImpersonationService;
use App\Services\Mfa\MfaPolicy;
use Carbon\Carbon;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Step-up for sensitive actions: the person must have entered a code in the last
 * `mfa.step_up_minutes`, even if their session or trusted browser already got them in.
 *
 *  - JSON/axios calls get 428 {mfa_step_up:true}; the front end asks for a code and retries.
 *  - Inertia visits and plain navigations are sent to the full-page step-up and come back after.
 *  - People with no second factor (not enrolled, voluntary period) are not blocked: there is nothing to prove.
 */
class RequireFreshMfa
{
    public function __construct(private ImpersonationService $impersonation, private MfaPolicy $policy) {}

    /**
     * @param  string|null  $onlyWhenRolesIn  Name of a request input that carries role ids. When given, the check only
     *                                        applies if the request would actually change roles (for create: any role;
     *                                        for edit: a set different from the person's current roles).
     */
    public function handle(Request $request, Closure $next, ?string $onlyWhenRolesIn = null): Response
    {
        if ($onlyWhenRolesIn !== null && ! $this->changesRoles($request, $onlyWhenRolesIn)) {
            return $next($request);
        }

        $user = $request->user();

        if (! $user instanceof User || $this->impersonation->isImpersonatingEmployee($request) || ! $this->policy->mustChallenge($user)) {
            return $next($request);
        }

        $stamp = $request->session()->get(EnsureMfa::SESSION_FRESH);
        if ($stamp && Carbon::parse($stamp)->gt(now()->subMinutes((int) config('mfa.step_up_minutes')))) {
            return $next($request);
        }

        if ($request->header('X-Inertia')) {
            $request->session()->put('url.intended', url()->previous());

            return Inertia::location(route('mfa.step-up'));
        }

        if ($request->expectsJson()) {
            return response()->json(['mfa_step_up' => true, 'message' => 'Enter a code from your authenticator app to continue.'], 428);
        }

        $request->session()->put('url.intended', $request->isMethod('GET') ? $request->fullUrl() : url()->previous());

        return redirect()->route('mfa.step-up');
    }

    private function changesRoles(Request $request, string $input): bool
    {
        if (! $request->has($input)) {
            return false;
        }

        $submitted = collect($request->input($input, []))->map(fn ($id) => (int) $id)->filter()->unique()->sort()->values()->all();
        $targetId = $request->route('id') ?? $request->route('user');

        if ($targetId === null) {
            return $submitted !== []; // creating someone with roles
        }

        $current = \App\Models\User::find($targetId)?->roles()->pluck('roles.id')->map(fn ($id) => (int) $id)->sort()->values()->all() ?? [];

        return $submitted !== $current;
    }
}

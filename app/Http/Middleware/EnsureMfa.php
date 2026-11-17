<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\Impersonation\ImpersonationService;
use App\Services\Mfa\MfaPolicy;
use App\Services\Mfa\TrustedDeviceService;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Second-factor gate for employee web sessions.
 *
 * Runs after the first factor (Google). The session must carry `mfa_verified_at`
 * (or the browser must hold a valid trusted-device cookie) before an enrolled
 * employee can reach anything; while enforcement is on, un-enrolled employees
 * are sent to set MFA up. A remember-me cookie alone never satisfies this.
 */
class EnsureMfa
{
    public const SESSION_VERIFIED = 'mfa_verified_at';

    public const SESSION_FRESH = 'mfa_fresh_at';

    public function __construct(
        private ImpersonationService $impersonation,
        private MfaPolicy $policy,
        private TrustedDeviceService $devices,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user instanceof User || $this->isExempted($request, $user)) {
            return $next($request);
        }

        if ($this->policy->mustChallenge($user)) {
            if ($request->session()->has(self::SESSION_VERIFIED)) {
                return $this->passkeyGate($request, $user, $next);
            }

            if ($this->devices->isTrusted($user, $request)) {
                $request->session()->put(self::SESSION_VERIFIED, now()->toIso8601String());

                return $this->passkeyGate($request, $user, $next);
            }

            return $this->deny($request, 'mfa.challenge');
        }

        if ($this->policy->mustEnroll($user)) {
            return $this->deny($request, 'mfa.setup');
        }

        return $next($request);
    }

    /** Verified people on a role that requires a passkey are sent to add one first (the routes that let them do it stay open). */
    private function passkeyGate(Request $request, User $user, Closure $next): Response
    {
        $name = (string) $request->route()?->getName();
        $wayOut = str_starts_with($name, 'mfa.passkeys.') || str_starts_with($name, 'mfa.step-up') || str_starts_with($name, 'mfa.trust');

        if (! $wayOut && $this->policy->mustRegisterPasskey($user)) {
            return $this->deny($request, 'mfa.setup');
        }

        return $next($request);
    }

    /** Requests that never need the second factor: viewing-as sessions, MFA challenge/setup and auth routes, health pings, non-employees. */
    private function isExempted(Request $request, User $user): bool
    {
        if ($this->impersonation->isImpersonatingEmployee($request)) {
            return true;
        }

        $name = (string) $request->route()?->getName();
        if (str_starts_with($name, 'mfa.challenge') || str_starts_with($name, 'mfa.setup') || $name === 'mfa.guide'
            || in_array($name, ['logout', 'auth.google', 'auth.google.callback', 'health'], true)) {
            return true;
        }

        return ! $user->isEmployeeAccount();
    }

    private function deny(Request $request, string $routeName): Response
    {
        $target = route($routeName);

        if ($request->header('X-Inertia')) {
            return Inertia::location($target);
        }

        if ($request->expectsJson()) {
            return response()->json(['mfa_required' => true, 'redirect' => $target], 401);
        }

        if ($request->isMethod('GET')) {
            $request->session()->put('url.intended', $request->fullUrl());
        }

        return redirect()->to($target);
    }
}

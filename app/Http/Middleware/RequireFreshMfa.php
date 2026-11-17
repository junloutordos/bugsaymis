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

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user instanceof User || $this->impersonation->isActive($request) || ! $this->policy->mustChallenge($user)) {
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
}

<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Impersonation\ImpersonationService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps a "view as" session honest: it ends on expiry, when the admin loses
 * their standing, or when the target is deactivated, and it refuses the
 * actions that must never be done in someone else's name.
 */
class EnforceImpersonation
{
    public function __construct(private ImpersonationService $impersonation) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->impersonation->isActive($request)) {
            return $next($request);
        }

        $routeName = $request->route()?->getName();
        if ($routeName === 'impersonate.leave') {
            return $next($request);
        }

        $admin = User::with('roles')->find($this->impersonation->impersonatorId($request));
        if (! $admin || $admin->status === 'inactive' || ! $admin->isSuperAdmin()) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return $this->deny($request, route('login'), 'Your session ended. Please sign in again.');
        }

        if ($this->impersonation->hasExpired($request)) {
            $this->impersonation->leave($request, 'expired');

            return $this->deny($request, route('dashboard'), 'The "view as" session reached its time limit and was ended.');
        }

        $target = Auth::user();
        if ($this->impersonation->isImpersonatingStudent($request)) {
            if ($this->impersonation->viewedStudentIsWithdrawn($request)) {
                $this->impersonation->leave($request, 'target_inactive');

                return $this->deny($request, route('dashboard'), 'That student was withdrawn, so the "view as" session was ended.');
            }
            $target = null; // on the web guard the signed-in user is still the admin
        } elseif ($target && $target->status === 'inactive') {
            $this->impersonation->leave($request, 'target_inactive');

            return $this->deny($request, route('dashboard'), 'That account was deactivated, so the "view as" session was ended.');
        }

        if ($routeName && in_array($routeName, (array) config('impersonation.blocked_routes', []), true)) {
            AuditLogger::log([
                'user_id' => $target?->id,
                'impersonator_id' => $admin->id,
                'action' => 'impersonation.blocked',
                'new_values' => ['route' => $routeName, 'method' => $request->method()],
            ]);

            abort(403, 'This action is not available while viewing as another user.');
        }

        return $next($request);
    }

    private function deny(Request $request, string $url, string $message): Response
    {
        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['message' => $message, 'redirect' => $url], 401);
        }

        return redirect($url)->with('warning', $message);
    }
}

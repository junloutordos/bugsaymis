<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Impersonation\ImpersonationService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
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

        // The viewed employee is no longer the signed-in user (logged out, or someone else signed in on this
        // browser): end the session without ever signing the admin in.
        if ($this->impersonation->isImpersonatingEmployee($request)
            && (! Auth::check() || Auth::id() !== (int) $request->session()->get(ImpersonationService::KEY_TARGET, Auth::id()))) {
            $this->impersonation->leave($request, 'orphaned');

            return $next($request);
        }

        $admin = User::with('roles')->find($this->impersonation->impersonatorId($request));
        if (! $admin || $admin->status === 'inactive' || $admin->isSuspended() || ! $admin->isSuperAdmin()) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return $this->deny($request, route('login'), 'Your session ended. Please sign in again.');
        }

        if ($this->impersonation->hasExpired($request)) {
            $this->impersonation->leave($request, 'expired');

            return $this->deny($request, route('dashboard'), 'The proxy session reached its time limit and was ended.');
        }

        $target = Auth::user();
        if ($this->impersonation->isImpersonatingStudent($request)) {
            if ($this->impersonation->viewedStudentIsWithdrawn($request)) {
                $this->impersonation->leave($request, 'target_inactive');

                return $this->deny($request, route('dashboard'), 'That student was withdrawn, so the proxy session was ended.');
            }
            $target = null; // on the web guard the signed-in user is still the admin
        } elseif ($target && $target->status === 'inactive') {
            $this->impersonation->leave($request, 'target_inactive');

            return $this->deny($request, route('dashboard'), 'That account was deactivated, so the proxy session was ended.');
        } elseif ($target && $target->isSuspended()) {
            $this->impersonation->leave($request, 'target_inactive');

            return $this->deny($request, route('dashboard'), 'That account was suspended, so the proxy session was ended.');
        }

        if ($routeName && in_array($routeName, (array) config('impersonation.blocked_routes', []), true)) {
            $this->impersonation->bump('blocked_count');
            AuditLogger::log([
                'user_id' => $target?->id,
                'impersonator_id' => $admin->id,
                'impersonation_session_id' => $this->impersonation->sessionIdForMail(),
                'action' => 'impersonation.blocked',
                'new_values' => ['route' => $routeName, 'method' => $request->method()],
            ]);

            abort(403, 'This action is not available while viewing as another user.');
        }

        // Every request, GET included: some GET routes change state (e.g. emailed approve links).
        if ($this->impersonation->isImpersonatingEmployee($request)) {
            return $this->withRehearsal($request, $next, $target, $admin);
        }

        return $next($request);
    }

    /**
     * Every write made while viewing as an employee runs inside a transaction. Plain writes are committed
     * (and audited as the admin); if a signing step ran, the whole request is rolled back instead and the
     * caller is told it was a Rehearsal.
     */
    private function withRehearsal(Request $request, Closure $next, ?User $target, User $admin): Response
    {
        $this->impersonation->resetRehearsal();

        // The admin cannot type the target's PIN; let the PIN box stay empty in Rehearsal.
        if ($this->impersonation->rehearsalApplies($request) && $target && ! empty($target->signature_pin) && ! $request->filled('pin')) {
            $request->merge(['pin' => '000000']);
        }

        DB::beginTransaction();
        $level = DB::transactionLevel();
        $this->impersonation->beginRehearsalScope();

        try {
            $response = $next($request);
        } catch (\Throwable $e) {
            $this->settle($level);
            throw $e;
        }

        if (! $this->settle($level)) {
            // A committed change made in someone else's name: always leave a trace naming the admin.
            if (! $request->isMethodSafe()) {
                $this->impersonation->bump('actions_count');
                AuditLogger::log([
                    'user_id' => $target?->id,
                    'impersonator_id' => $admin->id,
                    'action' => 'impersonation.action',
                    'new_values' => ['route' => $request->route()?->getName(), 'method' => $request->method(), 'status' => $response->getStatusCode()],
                ]);
            }

            return $response;
        }

        $this->impersonation->bump('rehearsals_count');
        $response->headers->set('X-Impersonation-Rehearsal', '1');
        if ($request->hasSession()) {
            $request->session()->forget('success');
            $request->session()->flash('impersonation_rehearsal', true);
            $request->session()->flash('warning', 'Rehearsal only — nothing was saved or signed.');
        }

        AuditLogger::log([
            'user_id' => $target?->id,
            'impersonator_id' => $admin->id,
            'action' => 'impersonation.rehearsal',
            'new_values' => ['route' => $request->route()?->getName(), 'method' => $request->method(), 'status' => $response->getStatusCode()],
        ]);

        return $response;
    }

    /** Rolls back when a signing step ran, otherwise commits. Returns true when it rolled back. */
    private function settle(int $level): bool
    {
        $this->impersonation->endRehearsalScope();

        if ($this->impersonation->isRehearsing()) {
            DB::rollBack($level - 1);

            return true;
        }

        if (DB::transactionLevel() >= $level) {
            DB::commit();
        }

        return false;
    }

    private function deny(Request $request, string $url, string $message): Response
    {
        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['message' => $message, 'redirect' => $url], 401);
        }

        return redirect($url)->with('warning', $message);
    }
}

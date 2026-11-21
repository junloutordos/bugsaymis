<?php

namespace App\Http\Middleware;

use App\Services\SystemSettings;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Admin "Idle timeout": signs a continuous web session out completely after N minutes without a request.
 *
 * Runs after StartSession (appended to the web group) and before the view-as, suspension and MFA guards. Every
 * authenticated web request counts as activity and refreshes `last_activity_at` in the session. The stamp belongs to
 * the session, so "view as" shares the real person's timer. Sign-out mirrors the logout route — guard logout (forgets
 * the remember-me cookie and cycles its token), invalidate, new CSRF token — so the remember cookie cannot silently
 * sign the person back in. A session with no stamp is stamped now and let through (never treated as idle). While
 * the setting is off, a leftover stamp is forgotten so re-enabling later never signs out people who were active.
 *
 * Known limitations:
 *  - Remember-me bypass: when a session ends (lifetime expiry, Redis failover/flush, browser restart with
 *    expire_on_close) the remember cookie signs the person back in to a new, unstamped session, and the idle timer
 *    starts over. The timeout therefore applies to continuous sessions only.
 *  - Background pollers keep a session alive: there is no polling convention to exclude, so a page left open that
 *    polls (e.g. Watchtower Active Users, every 60 s) counts as activity.
 */
class EnforceIdleTimeout
{
    public const SESSION_KEY = 'last_activity_at';

    public const MIN_MINUTES = 5;

    public const MAX_MINUTES = 480;

    public function __construct(private SystemSettings $settings) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->hasSession()) {
            return $next($request);
        }

        $limit = $this->limit();
        if ($limit === null) {
            // One write, only when a stamp from an earlier enabled period is still there.
            if ($request->session()->has(self::SESSION_KEY)) {
                $request->session()->forget(self::SESSION_KEY);
            }

            return $next($request);
        }

        $guard = Auth::guard('web');
        if (! $guard->check()) {
            return $next($request);
        }

        $session = $request->session();
        $now = Carbon::now()->getTimestamp();
        $last = $session->get(self::SESSION_KEY);

        if (is_numeric($last) && $now - (int) $last > $limit * 60) {
            return $this->signOut($request, $limit);
        }

        $session->put(self::SESSION_KEY, $now);

        return $next($request);
    }

    private function signOut(Request $request, int $limit): Response
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        $message = "You were signed out after {$limit} minutes of inactivity.";
        $login = route('login');

        // Flashed on the new session so the login page can say why.
        $request->session()->flash('warning', $message);

        if ($request->header('X-Inertia')) {
            return Inertia::location($login);
        }

        if ($request->expectsJson()) {
            return response()->json(['message' => $message, 'idle_timeout' => true, 'redirect' => $login], 401);
        }

        return redirect()->to($login);
    }

    /** Clamped idle limit in minutes, or null when disabled / not a positive whole number. */
    private function limit(): ?int
    {
        $value = $this->settings->get('security.idle_timeout_minutes');
        $value = is_bool($value) || is_array($value) ? false : filter_var($value, FILTER_VALIDATE_INT);
        if ($value === false || $value <= 0) {
            return null;
        }

        return max(self::MIN_MINUTES, min(self::MAX_MINUTES, $value));
    }
}

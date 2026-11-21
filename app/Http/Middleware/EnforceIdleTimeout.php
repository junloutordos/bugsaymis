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
 * Admin "Idle timeout": signs a web session out completely after N minutes without a request.
 *
 * Runs after StartSession (appended to the web group) and before the view-as, suspension and MFA guards. Every
 * authenticated web request counts as activity and refreshes `last_activity_at` in the session (there is no
 * background-poll convention to exclude). The stamp belongs to the session, so "view as" shares the real
 * person's timer. Sign-out mirrors the logout route — guard logout (forgets the remember-me cookie and cycles its
 * token), invalidate, new CSRF token — so the remember cookie cannot silently sign the person back in.
 *
 * A session that has expired under the session lifetime is replaced by the remember cookie with an empty one; when
 * the idle limit is no longer than the lifetime that return itself proves the limit was exceeded, so it is signed
 * out too. Null setting: no-op (nothing is written).
 */
class EnforceIdleTimeout
{
    public const SESSION_KEY = 'last_activity_at';

    public const MIN_MINUTES = 5;

    public const MAX_MINUTES = 480;

    public function __construct(private SystemSettings $settings) {}

    public function handle(Request $request, Closure $next): Response
    {
        $limit = $this->limit();
        if ($limit === null || ! $request->hasSession()) {
            return $next($request);
        }

        $guard = Auth::guard('web');
        if (! $guard->check()) {
            return $next($request);
        }

        $session = $request->session();
        $now = Carbon::now()->getTimestamp();
        $last = $session->get(self::SESSION_KEY);

        $expired = is_numeric($last)
            ? $now - (int) $last > $limit * 60
            : $guard->viaRemember() && $limit <= (int) config('session.lifetime');

        if ($expired) {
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

<?php

namespace App\Http\Middleware;

use App\Services\SystemSettings;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Applies the admin "Session lifetime" setting to config('session.lifetime') for this request.
 *
 * Must run BEFORE StartSession (it is prepended to the web group): SessionManager builds the session handler
 * lazily on first use and passes it the lifetime from config at that moment (DatabaseSessionHandler expires a
 * row whose last_activity is older than it at read time), and StartSession reads config again for the cookie
 * expiry and garbage collection. Reads go through SystemSettings (cache/DB, never the session) and never throw;
 * an absent or unusable value leaves config untouched. Web stack only, so Sanctum tokens are unaffected.
 */
class ApplySecuritySettings
{
    public const MIN_LIFETIME = 15;

    public const MAX_LIFETIME = 1440;

    public function __construct(private SystemSettings $settings) {}

    public function handle(Request $request, Closure $next): Response
    {
        $minutes = $this->lifetime();
        if ($minutes !== null && $minutes !== (int) config('session.lifetime')) {
            config(['session.lifetime' => $minutes]);
        }

        return $next($request);
    }

    /** Clamped stored lifetime, or null when the value is missing or not a positive whole number. */
    private function lifetime(): ?int
    {
        $value = $this->settings->get('security.session_lifetime_minutes');
        $value = is_bool($value) || is_array($value) ? false : filter_var($value, FILTER_VALIDATE_INT);
        if ($value === false || $value <= 0) {
            return null;
        }

        return max(self::MIN_LIFETIME, min(self::MAX_LIFETIME, $value));
    }
}

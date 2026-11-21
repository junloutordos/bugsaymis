<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\Impersonation\ImpersonationService;
use App\Services\SystemSettings;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * In-app maintenance mode (System Settings → Maintenance). Web gets the Errors/Maintenance page, API/JSON gets
 * {message, ends_at}; both 503 + Retry-After. Never blocks Administrators, the bypass lists, the ALB health check,
 * ADMS devices, or the sign-in / MFA / settings routes an Administrator needs to switch it off.
 *
 * Runs before route-level `auth` (registered in the middleware priority list just ahead of AuthenticatesRequests),
 * so guests see the maintenance page instead of a login redirect / 401. It therefore also runs before
 * HandleInertiaRequests and the view-as guards, which is why it checks the impersonating admin itself.
 */
class EnforceMaintenance
{
    private const DEFAULT_RETRY_AFTER = 600;

    private const EXEMPT_ROUTE_NAMES = ['health', 'login', 'logout', 'impersonate.leave'];

    private const EXEMPT_ROUTE_PREFIXES = ['mfa.challenge', 'mfa.setup', 'mfa.step-up', 'mfa.trust'];

    private const EXEMPT_PATHS = [
        'health', 'login', 'logout', 'auth/*', 'admin/settings', 'admin/settings/*',
        // Machine-to-server, no human UI: ADMS terminals, the Atlas Sentinel agent (incl. the biometric-punch bridge)
        // and signed provider webhooks (SNS drops a message after a short retry window).
        'iclock/*', 'api/ict-agent/*', 'api/webhooks/*',
    ];

    public function __construct(private SystemSettings $settings, private ImpersonationService $impersonation) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->settings->maintenanceActive() || $this->exemptRoute($request) || $this->exemptUser($request) || $this->exemptIp($request)) {
            return $next($request);
        }

        $message = (string) $this->settings->get('maintenance.message');
        $endsAt = $this->endsAt();
        $retryAfter = $endsAt && $endsAt->isFuture()
            ? max(1, (int) ceil(Carbon::now()->diffInSeconds($endsAt, true)))
            : self::DEFAULT_RETRY_AFTER;
        $endsIso = $endsAt?->toIso8601String();

        if ($request->is('api/*') || ($request->expectsJson() && ! $request->header('X-Inertia'))) {
            return response()->json(['message' => $message, 'ends_at' => $endsIso], 503, ['Retry-After' => (string) $retryAfter]);
        }

        $response = Inertia::render('Errors/Maintenance', ['message' => $message, 'ends_at' => $endsIso])
            ->toResponse($request)
            ->setStatusCode(503);
        $response->headers->set('Retry-After', (string) $retryAfter);

        return $response;
    }

    private function exemptRoute(Request $request): bool
    {
        $name = $request->route()?->getName();
        if ($name !== null) {
            if (in_array($name, self::EXEMPT_ROUTE_NAMES, true)) {
                return true;
            }
            foreach (self::EXEMPT_ROUTE_PREFIXES as $prefix) {
                if ($name === $prefix || str_starts_with($name, $prefix.'.')) {
                    return true;
                }
            }
        }

        return $request->is(...self::EXEMPT_PATHS);
    }

    private function exemptUser(Request $request): bool
    {
        $user = $request->is('api/*') ? $request->user('sanctum') : $request->user();
        if (! $user instanceof User) {
            return false;
        }

        if ($user->isSuperAdmin()) {
            return true;
        }

        $ids = array_map('intval', (array) $this->settings->get('maintenance.bypass_user_ids'));
        if (in_array((int) $user->id, $ids, true)) {
            return true;
        }

        // "View as": the signed-in user is the target; the real person is the impersonating Administrator.
        if ($request->hasSession() && ($adminId = $this->impersonation->impersonatorId($request)) !== null) {
            return (bool) User::with('roles')->find($adminId)?->isSuperAdmin();
        }

        return false;
    }

    private function exemptIp(Request $request): bool
    {
        $ranges = array_values(array_filter((array) $this->settings->get('maintenance.bypass_ips'), fn ($v) => is_string($v) && $v !== ''));
        $ip = $this->clientIp($request);

        return $ranges !== [] && $ip !== null && IpUtils::checkIp($ip, $ranges);
    }

    /**
     * Real client IP. In production nginx (docker/nginx-app.conf) already rewrites REMOTE_ADDR from CF-Connecting-IP
     * for traffic from the ALB, and the ALB only accepts Cloudflare, so both agree. A validated CF-Connecting-IP is read
     * first so the match holds even where nginx has no real_ip config. The fallback is REMOTE_ADDR, not $request->ip():
     * with trustProxies('*') ip() follows a client-supplied X-Forwarded-For, which would make the bypass forgeable.
     */
    private function clientIp(Request $request): ?string
    {
        $cf = $request->headers->get('CF-Connecting-IP');
        if ($cf && filter_var($cf, FILTER_VALIDATE_IP)) {
            return $cf;
        }

        return $request->server('REMOTE_ADDR');
    }

    private function endsAt(): ?Carbon
    {
        $value = $this->settings->get('maintenance.ends_at');
        if (! $value) {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (Throwable) {
            return null;
        }
    }
}

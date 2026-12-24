<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: [
            __DIR__.'/../routes/web.php',
            __DIR__.'/../routes/ams.php',
            __DIR__.'/../routes/calendar.php',
            __DIR__.'/../routes/adms.php',
            __DIR__.'/../routes/mfa.php',
        ],
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
        apiPrefix: 'api',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Only the scheme is taken from the proxy chain (Cloudflare → ALB). X-Forwarded-For and -Host are
        // client-forgeable: nginx's real_ip already puts the true client IP in REMOTE_ADDR, and Host is preserved.
        $middleware->prepend(\App\Http\Middleware\TrustKnownHosts::class);

        $middleware->trustProxies(at: '*', headers: \Illuminate\Http\Request::HEADER_X_FORWARDED_PROTO);

        // FacePro2 and other direct-ADMS biometric terminals POST here with
        // no CSRF token — they're hardware, not a browser session. Trust
        // boundary is the SN-allowlist check inside AdmsPushController.
        $middleware->validateCsrfTokens(except: [
            'iclock/*',
            // Mail clients POST the one-click List-Unsubscribe link with no session; the signed URL is the credential.
            'digest/unsubscribe/*',
            // Public, stateless "is this file an official copy" check on the QR verification pages; throttled, writes nothing.
            'verify/pdf-check',
        ]);

        // Admin "Session lifetime" override: must run before StartSession, which builds the session handler and
        // the cookie expiry from config('session.lifetime'). Web only, so Sanctum tokens are unaffected.
        $middleware->web(prepend: [
            \App\Http\Middleware\ApplySecuritySettings::class,
        ]);

        $middleware->web(append: [
            \App\Http\Middleware\AssignRequestId::class,
            \App\Http\Middleware\HandleInertiaRequests::class,
            \Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets::class,
            \App\Http\Middleware\AtlasRequestStatsMiddleware::class,
            \App\Http\Middleware\CaptureSignedPdfs::class,
            // Admin "Idle timeout": needs the started session; signs an idle session out before the view-as,
            // suspension and MFA guards can redirect it anywhere else.
            \App\Http\Middleware\EnforceIdleTimeout::class,
            \App\Http\Middleware\EnsureActingAsWindowValid::class,
            \App\Http\Middleware\EnforceImpersonation::class,
            // In-app maintenance mode. Its real position comes from the priority list below, not from here.
            \App\Http\Middleware\EnforceMaintenance::class,
            // After the view-as / acting-as guards (they hand the session back to the real person first),
            // before EnsureMfa so a suspended account never reaches the second-factor screens.
            \App\Http\Middleware\EnsureNotSuspended::class,
            \App\Http\Middleware\EnsureMfa::class,
            // Holiday greeting in place of the signed-in pages. After MFA, so it never stands in for the second factor.
            \App\Http\Middleware\EnforceHolidayBreak::class,
            // Last: only a fully signed-in person is asked to accept policies. Off until one is published.
            \App\Http\Middleware\EnsurePolicyAccepted::class,
        ]);

        $middleware->api(prepend: [
            \App\Http\Middleware\EnforceMaintenance::class,
        ]);
        $middleware->api(append: [
            \App\Http\Middleware\RecordApiPresence::class,
        ]);

        // EnforceMaintenance must run after StartSession (it reads the signed-in user) but before route-level
        // `auth` / `auth:sanctum` (AuthenticatesRequests), so guests get the 503 page / JSON rather than a
        // login redirect or a 401 (which the mobile app treats as "signed out"). Laravel sorts the gathered
        // middleware by this list, so in the web stack it lands right after ValidateCsrfToken, before
        // SubstituteBindings, HandleInertiaRequests and the view-as guards.
        $middleware->prependToPriorityList(
            before: \Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests::class,
            prepend: \App\Http\Middleware\EnforceMaintenance::class,
        );

        // Register custom middleware
        $middleware->alias([
            'role'          => \App\Http\Middleware\RoleMiddleware::class,
            'permission'    => \App\Http\Middleware\CheckPermission::class,
            'passkeys.enabled' => \App\Http\Middleware\EnsurePasskeysEnabled::class,
            'mfa.fresh'     => \App\Http\Middleware\RequireFreshMfa::class,
            'not.suspended' => \App\Http\Middleware\EnsureNotSuspended::class,
            'maintenance'   => \App\Http\Middleware\EnforceMaintenance::class,
            'dyna.access'   => \App\Http\Middleware\EnsureDynaAccess::class,
            'hazard.access' => \App\Http\Middleware\EnsureHazardAccess::class,
            'iheat.access' => \App\Http\Middleware\EnsureIHeatAccess::class,
            'no-self-approval' => \App\Http\Middleware\NoSelfApproval::class,
            'link-recipient' => \App\Http\Middleware\EnsureLinkRecipient::class,
            'pshs.email'    => \App\Http\Middleware\EnsurePshsEmail::class,
            'employee'      => \App\Http\Middleware\EnsureEmployeeAccount::class,
            'student.portal'=> \App\Http\Middleware\StudentPortalMiddleware::class,
            'student.campus'=> \App\Http\Middleware\EnsureStudentOnCampus::class,
            'swr.agent'     => \App\Http\Middleware\SoftwareRequestAgentToken::class,
            'ict-agent'     => \App\Http\Middleware\EnsureAtlasSentinelDevice::class,
            'attendance.device' => \App\Http\Middleware\EnsureStudentAttendanceDevice::class,
            'attendance.device-mode' => \App\Http\Middleware\EnsureStudentAttendanceDeviceMode::class,
            'attendance.photo' => \App\Http\Middleware\EnsureStudentAttendancePhotoAccess::class,
            'attendance.scanner' => \App\Http\Middleware\EnsureStudentAttendanceScannerAccess::class,
            'ensure.student.active' => \App\Http\Middleware\EnsureStudentIsActive::class,
            'student.only' => \App\Http\Middleware\EnsureStudentPrincipal::class,
            'parent.only' => \App\Http\Middleware\EnsureParentPrincipal::class,
            'student.audit' => \App\Http\Middleware\AuditStudentActivity::class,
            'student.audit.signin' => \App\Http\Middleware\AuditStudentSignIn::class,
        ]);
    })

    ->withExceptions(function (Exceptions $exceptions): void {
        // One renderer for every module: structured payload for JSON, flashed payload for
        // Inertia mutations (so the SPA never full-page-navigates to raw HTML), and the
        // Errors/ErrorScreen page for navigations. See App\Support\Errors\ErrorRenderer.
        $exceptions->render(function (\Throwable $e, \Illuminate\Http\Request $request) {
            return \App\Support\Errors\ErrorRenderer::render($e, $request);
        });
    })->create();

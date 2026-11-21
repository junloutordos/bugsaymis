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
        // Trust all proxies so HTTPS is detected correctly behind Cloudflare → ALB
        $middleware->trustProxies(at: '*');

        // FacePro2 and other direct-ADMS biometric terminals POST here with
        // no CSRF token — they're hardware, not a browser session. Trust
        // boundary is the SN-allowlist check inside AdmsPushController.
        $middleware->validateCsrfTokens(except: [
            'iclock/*',
        ]);

        $middleware->web(append: [
            \App\Http\Middleware\AssignRequestId::class,
            \App\Http\Middleware\HandleInertiaRequests::class,
            \Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets::class,
            \App\Http\Middleware\AtlasRequestStatsMiddleware::class,
            \App\Http\Middleware\EnsureActingAsWindowValid::class,
            \App\Http\Middleware\EnforceImpersonation::class,
            // After the view-as / acting-as guards (they hand the session back to the real person first),
            // before EnsureMfa so a suspended account never reaches the second-factor screens.
            \App\Http\Middleware\EnsureNotSuspended::class,
            \App\Http\Middleware\EnsureMfa::class,
        ]);

        // Register custom middleware
        $middleware->alias([
            'role'          => \App\Http\Middleware\RoleMiddleware::class,
            'permission'    => \App\Http\Middleware\CheckPermission::class,
            'passkeys.enabled' => \App\Http\Middleware\EnsurePasskeysEnabled::class,
            'mfa.fresh'     => \App\Http\Middleware\RequireFreshMfa::class,
            'not.suspended' => \App\Http\Middleware\EnsureNotSuspended::class,
            'dyna.access'   => \App\Http\Middleware\EnsureDynaAccess::class,
            'hazard.access' => \App\Http\Middleware\EnsureHazardAccess::class,
            'no-self-approval' => \App\Http\Middleware\NoSelfApproval::class,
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

<?php

namespace App\Http\Middleware;

use App\Services\HolidayBreak;
use App\Services\Impersonation\ImpersonationService;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sends signed-in staff and Student Portal users to the holiday greeting while the break is on. Runs after two-step
 * sign-in. Administrators and allowed users are only stopped on a page load, and only until they press Continue.
 */
class EnforceHolidayBreak
{
    public function __construct(private HolidayBreak $break, private ImpersonationService $impersonation) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->hasSession() || $request->routeIs(config('policies.exempt_routes')) || $request->routeIs('impersonate.leave')) {
            return $next($request);
        }

        $area = $this->area($request);
        if ($area === null || ! $this->break->active() || $this->isViewingAs($request)) {
            return $next($request);
        }

        $pageLoad = $request->isMethod('GET') && ($request->header('X-Inertia')
            ? ! $request->header('X-Inertia-Partial-Data')
            : ! $request->expectsJson() && $request->header('Sec-Fetch-Dest', 'document') === 'document');

        if ($area === 'staff' && $this->break->canSkip($request->user())) {
            // The settings page is where the break is ended, so it is always one click away.
            if (! $pageLoad || $request->session()->has(HolidayBreak::SESSION_CONTINUED) || $request->routeIs('admin.settings')) {
                return $next($request);
            }
            $request->session()->put(HolidayBreak::SESSION_INTENDED, $request->fullUrl());
        }

        $target = route($area === 'student' ? 'student-portal.holiday.show' : 'holiday.show');

        if ($request->header('X-Inertia')) {
            return Inertia::location($target);
        }

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Atlas is on a holiday break and opens again on '.$this->break->endsAt()->format('l, F j').'.',
                'holiday_break' => true,
                'redirect' => $target,
            ], 403);
        }

        return redirect()->to($target);
    }

    /** Which signed-in area this page belongs to; null for public pages, kiosks and anyone not signed in. */
    private function area(Request $request): ?string
    {
        $middleware = collect($request->route()?->gatherMiddleware() ?? [])->filter(fn ($m) => is_string($m));

        if ($middleware->contains('student.portal')) {
            return $request->session()->has('student_pisaysystemID') ? 'student' : null;
        }

        return $request->user() && $middleware->contains(fn ($m) => (bool) preg_match('/^auth(:.*)?$/', $m)) ? 'staff' : null;
    }

    private function isViewingAs(Request $request): bool
    {
        return $this->impersonation->isActive($request) || $request->session()->has(ImpersonationService::KEY_STUDENT_IMPERSONATOR);
    }
}

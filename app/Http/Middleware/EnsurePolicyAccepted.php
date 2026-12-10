<?php

namespace App\Http\Middleware;

use App\Services\Policy\PolicyActor;
use App\Services\Policy\PolicyService;
use App\Services\Policy\PolicySubject;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Asks employees and Student Portal users to accept published policies. Does nothing until one is
 * published. Before the required date it only interrupts page loads and can be postponed.
 */
class EnsurePolicyAccepted
{
    private const SESSION_OK = 'policies.ok';

    public const SESSION_INTENDED = 'policies.intended';

    public function __construct(private PolicyService $policies, private PolicyActor $actor) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->hasSession() || ! $this->needsSignIn($request) || $request->routeIs(config('policies.exempt_routes'))) {
            return $next($request);
        }

        if (! $this->policies->published()) {
            return $next($request);
        }

        $subject = PolicySubject::fromRequest($request);

        if (! $subject || $this->actor->isSomeoneElse($request)) {
            return $next($request);
        }

        $ok = $subject->id().'@'.$this->policies->stamp();

        if ($request->session()->get(self::SESSION_OK) === $ok) {
            return $next($request);
        }

        $pending = $this->policies->pending($subject);

        if (! $pending) {
            $request->session()->put(self::SESSION_OK, $ok);

            return $next($request);
        }

        // A real navigation: not a background refresh of the page already open, an API call or an image.
        $pageLoad = $request->isMethod('GET') && ($request->header('X-Inertia')
            ? ! $request->header('X-Inertia-Partial-Data')
            : ! $request->expectsJson() && $request->header('Sec-Fetch-Dest', 'document') === 'document');

        if (! $this->policies->isMandatory($pending) && (! $pageLoad || $this->policies->isSnoozed($subject))) {
            return $next($request);
        }

        $target = route($subject->isStudent() ? 'student-portal.policies.review' : 'policies.review');

        if ($pageLoad) {
            $request->session()->put(self::SESSION_INTENDED, $request->fullUrl());
        }

        if ($request->header('X-Inertia')) {
            return Inertia::location($target);
        }

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Please review the updated Atlas policies before continuing.',
                'policy_required' => true,
                'redirect' => $target,
            ], 403);
        }

        return redirect()->to($target);
    }

    /** Only signed-in areas ask: public pages, kiosks and verification links stay open to everyone. */
    private function needsSignIn(Request $request): bool
    {
        return collect($request->route()?->gatherMiddleware() ?? [])
            ->contains(fn ($m) => is_string($m) && preg_match('/^(auth(:.*)?|student\.portal)$/', $m));
    }
}

<?php

namespace App\Http\Middleware;

use App\Support\Rbac\RequestAccess;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Segregation of duties: nobody approves, declines or otherwise acts as an
 * approver on a request they filed themselves — whatever roles they hold,
 * Administrator included. Applied to the approval actions of the request
 * modules. Covers both authenticated in-app actions and signed e-mail links
 * (where the acting approver is identified by the {chief}/{gsu}/{fad}/{ocd} URL segment).
 */
class NoSelfApproval
{
    public const MESSAGE = 'You cannot act as an approver on your own request. It has been escalated to the next approver.';

    public function handle(Request $request, Closure $next): Response
    {
        $route = $request->route();
        if (! $route) {
            return $next($request);
        }

        // Signed e-mail links identify the acting approver by a URL segment; the name differs per stage.
        $actorIds = [$request->user()?->id];
        foreach (['chief', 'gsu', 'fad', 'ocd'] as $name) {
            $value = $route->parameter($name);
            $actorIds[] = is_numeric($value) ? (int) $value : null;
        }
        $actorIds = array_filter($actorIds);

        foreach ($route->parameters() as $param) {
            if (! $param instanceof Model) {
                continue;
            }
            foreach ($actorIds as $actorId) {
                if (RequestAccess::isRequester($actorId, $param)) {
                    return $this->deny($request);
                }
            }
        }

        return $next($request);
    }

    private function deny(Request $request): Response
    {
        if ($request->expectsJson()) {
            abort(403, self::MESSAGE);
        }

        if ($request->user()) {
            return back()->with('error', self::MESSAGE);
        }

        abort(403, self::MESSAGE);
    }
}

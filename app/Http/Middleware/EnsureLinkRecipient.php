<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * An emailed approval link names its approver in the URL ({chief}/{gsu}/{fad}/{ocd}) and the decision is recorded under
 * that name. The signature only proves the link is genuine, not who opened it, so a forwarded link is refused here.
 * A delegate acts inside the app, where the delegation is checked and recorded.
 */
class EnsureLinkRecipient
{
    public const MESSAGE = 'This approval link was sent to someone else. If you are acting for them, act on the request inside Atlas instead.';

    public function handle(Request $request, Closure $next): Response
    {
        foreach (['chief', 'gsu', 'fad', 'ocd'] as $name) {
            $approver = $request->route()?->parameter($name);
            abort_if($approver !== null && (int) $approver !== (int) $request->user()?->id, 403, self::MESSAGE);
        }

        return $next($request);
    }
}

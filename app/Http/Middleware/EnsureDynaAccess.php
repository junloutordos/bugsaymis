<?php

namespace App\Http\Middleware;

use App\Services\Atlas\Dyna\DynaAccess;
use App\Services\Impersonation\ImpersonationService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Gate for every Dyna surface. The decision itself lives in DynaAccess. */
class EnsureDynaAccess
{
    public function __construct(private readonly DynaAccess $access) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user) {
            return $request->expectsJson()
                ? response()->json(['message' => 'Unauthenticated.'], 401)
                : redirect()->route('login');
        }

        // Dyna is personal: chats, briefing and voice belong to the person, so an Administrator viewing as them must
        // not read or change any of it.
        if (app(ImpersonationService::class)->isActive($request)) {
            $message = "Dyna isn't available while viewing as another user.";

            return $request->expectsJson() ? response()->json(['message' => $message], 403) : abort(403, $message);
        }

        $decision = $this->access->decide($user);

        if (! $decision->allowed) {
            return $request->expectsJson()
                ? response()->json(['message' => $decision->message()], 403)
                : abort(403, $decision->message());
        }

        return $next($request);
    }
}

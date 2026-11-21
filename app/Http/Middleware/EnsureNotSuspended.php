<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Full lockout for suspended accounts. On the web stack it ends a live session on the very next request
 * (whatever the route) and renders the Suspended page directly — no redirect, so it can never loop. On the
 * Sanctum groups it turns token requests away with a 403. Expired suspensions pass (see User::isSuspended).
 */
class EnsureNotSuspended
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user instanceof User || ! $user->isSuspended()) {
            return $next($request);
        }

        try {
            Log::channel('security')->warning('Suspended account turned away', ['user_id' => $user->id, 'ip' => $request->ip(), 'path' => $request->path()]);
        } catch (\Throwable) {
            Log::warning('[security] Suspended account turned away', ['user_id' => $user->id]);
        }

        $reason = $user->suspension_reason;
        $until = $user->suspended_until?->toIso8601String();

        if ($request->hasSession()) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json([
                'message' => $user->suspensionMessage(),
                'reason' => $reason,
                'until' => $until,
            ], 403);
        }

        return Inertia::render('Auth/Suspended', ['reason' => $reason, 'until' => $until])
            ->toResponse($request)
            ->setStatusCode(403);
    }
}

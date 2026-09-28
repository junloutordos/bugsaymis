<?php

namespace App\Http\Middleware;

use App\Models\Student;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Blocks a withdrawn student's already-issued Sanctum token on every
 * subsequent request. A no-op for any other authenticated principal (e.g.
 * a Parent account on the same /api/mobile auth:sanctum group) — only
 * acts when the token actually belongs to a Student.
 */
class EnsureStudentIsActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user instanceof Student && $user->status === 'Withdrawn') {
            abort(403, 'This account is no longer active.');
        }

        return $next($request);
    }
}

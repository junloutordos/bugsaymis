<?php

namespace App\Http\Middleware;

use App\Models\Student;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guards the /api/mobile/student/* group. Student and ParentContact ids share
 * one number space and both authenticate via Sanctum, so without this a Parent
 * token reads the student whose id equals the parent's id.
 */
class EnsureStudentPrincipal
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($request->user() instanceof Student, 403, 'Student account required.');

        return $next($request);
    }
}

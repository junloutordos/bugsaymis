<?php

namespace App\Http\Middleware;

use App\Models\StudentAttendance\ParentContact;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guards the parent routes under /api/mobile. Student and ParentContact ids share one number space and both
 * authenticate via Sanctum, so without this a Student token acts as the parent whose id equals the student's id.
 */
class EnsureParentPrincipal
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($request->user() instanceof ParentContact, 403, 'Parent account required.');

        return $next($request);
    }
}

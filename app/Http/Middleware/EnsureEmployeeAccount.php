<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Restricts a route to employee accounts (not Student / Parent), per User::scopeEmployees(). */
class EnsureEmployeeAccount
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        abort_unless($user && User::employees()->whereKey($user->id)->exists(), 403);

        return $next($request);
    }
}

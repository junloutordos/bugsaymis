<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SoftwareRequestAgentToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = config('services.software_requests.agent_token_hash');
        $token = (string) $request->bearerToken();

        // Fail closed: no configured hash, or no token, never authenticates.
        if (! is_string($expected) || $expected === '' || $token === '' || ! hash_equals($expected, hash('sha256', $token))) {
            return response()->json(['message' => 'Unauthorized.'], 401);
        }

        return $next($request);
    }
}

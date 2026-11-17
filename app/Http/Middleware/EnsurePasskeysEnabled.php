<?php

namespace App\Http\Middleware;

use App\Services\Mfa\PasskeyService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Passkeys are an opt-in feature: while the flag is off, their routes simply do not exist. */
class EnsurePasskeysEnabled
{
    public function __construct(private PasskeyService $passkeys) {}

    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($this->passkeys->enabled(), 404);

        return $next($request);
    }
}

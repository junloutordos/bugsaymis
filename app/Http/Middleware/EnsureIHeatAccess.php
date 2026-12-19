<?php

namespace App\Http\Middleware;

use App\Services\IHeat\IHeatAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Usage: ->middleware('iheat.access:view') | 'self' | 'review' | 'manage'
 */
class EnsureIHeatAccess
{
    public function __construct(private IHeatAccess $access) {}

    public function handle(Request $request, Closure $next, string $ability = 'view'): Response
    {
        $user = $request->user();
        abort_unless($user, 403);

        $allowed = match ($ability) {
            'self'   => $this->access->canSelfAssess($user),
            'review' => $this->access->canReview($user),
            'manage' => $this->access->canManage($user),
            default  => $this->access->canView($user),
        };
        abort_unless($allowed, 403, 'You do not have access to iHEAT.');

        return $next($request);
    }
}

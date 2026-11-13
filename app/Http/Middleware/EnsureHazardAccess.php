<?php

namespace App\Http\Middleware;

use App\Services\HR\HazardAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Usage: ->middleware('hazard.access:view') | 'manage' | 'link'
 */
class EnsureHazardAccess
{
    public function __construct(private HazardAccess $access) {}

    public function handle(Request $request, Closure $next, string $ability = 'view'): Response
    {
        $user = $request->user();
        abort_unless($user, 403);

        $allowed = match ($ability) {
            'manage' => $this->access->canManage($user),
            'link'   => $this->access->canLinkCommittee($user),
            default  => $this->access->canView($user),
        };
        abort_unless($allowed, 403, 'You do not have access to Hazard Pay.');

        return $next($request);
    }
}

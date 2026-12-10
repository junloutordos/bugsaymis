<?php

namespace App\Services\Delegation;

use App\Models\AccessDelegation;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * Request-scoped "this action is being taken under a delegation". The delegate stays $request->user()
 * (their own PIN, signature and recorded approver); only AUTHORITY and STAGE checks ask for approver()
 * to learn whose authority applies. Set once by the Approvals Inbox after ApprovalAuthority confirms it.
 */
class ActingFor
{
    private const KEY = 'acting_for_delegation';

    public static function set(Request $request, AccessDelegation $delegation): void
    {
        $request->attributes->set(self::KEY, $delegation);
    }

    public static function delegation(Request $request): ?AccessDelegation
    {
        return $request->attributes->get(self::KEY);
    }

    /** Whose authority applies: the delegator under a delegation, otherwise the signed-in user. */
    public static function approver(Request $request): User
    {
        $d = self::delegation($request);

        return $d ? ($d->delegator ?? $request->user()) : $request->user();
    }
}

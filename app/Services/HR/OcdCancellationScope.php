<?php

namespace App\Services\HR;

use App\Models\User;

/**
 * Which cancellation requests the Campus Director (role OCD) decides: only documents that went through him.
 * Leave is his final stage, so leave that is forwarded to him or approved. A gate pass reaches him only when the
 * requester is a Division Chief or in his own office (status Division Approved, then OCD Approved); a regular
 * pass ends at the Division Chief (status Approved), so its cancellation is not his. Never his own request.
 */
class OcdCancellationScope
{
    public const LEAVE_STATUSES = ['forwarded', 'approved'];

    public const GATE_PASS_STATUSES = ['Division Approved', 'OCD Approved'];

    public static function isOcd(User $user): bool
    {
        return $user->hasRole('OCD');
    }

    public static function leaveStatusInScope(?string $status): bool
    {
        return in_array($status, self::LEAVE_STATUSES, true);
    }

    public static function gatePassStatusInScope(?string $status): bool
    {
        return in_array($status, self::GATE_PASS_STATUSES, true);
    }

    public static function decidesLeave(User $user, ?string $leaveStatus, int $requesterId): bool
    {
        return self::isOcd($user) && $requesterId !== (int) $user->id && self::leaveStatusInScope($leaveStatus);
    }

    public static function decidesGatePass(User $user, ?string $gatePassStatus, ?string $requesterBadge): bool
    {
        return self::isOcd($user)
            && (string) $requesterBadge !== (string) $user->badge_id
            && self::gatePassStatusInScope($gatePassStatus);
    }
}

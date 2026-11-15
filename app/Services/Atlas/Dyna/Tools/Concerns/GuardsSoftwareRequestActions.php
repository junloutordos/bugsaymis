<?php

namespace App\Services\Atlas\Dyna\Tools\Concerns;

use App\Models\SoftwareRequest;
use App\Models\User;
use App\Services\Atlas\Dyna\Actions\DynaActionException;
use App\Services\Impersonation\ImpersonationService;

/** The rules every software request action shares, applied at preview and again at commit. */
trait GuardsSoftwareRequestActions
{
    protected function guardEmployee(User $user): void
    {
        if (app(ImpersonationService::class)->isActive(request())) {
            throw new DynaActionException('Read-only while viewing as another user.');
        }
        if (! User::employees()->whereKey($user->id)->exists()) {
            throw new DynaActionException('Software requests are for employees.');
        }
    }

    protected function isReviewer(User $user): bool
    {
        return $user->isSuperAdmin() || $user->hasPermission('software-requests.manage');
    }

    /** The request, if this person owns it or reviews software requests. */
    protected function visibleRequest(User $user, string $number): SoftwareRequest
    {
        $r = SoftwareRequest::where('request_no', strtoupper(trim($number)))->first();
        if (! $r || ($r->user_id !== $user->id && ! $this->isReviewer($user))) {
            throw new DynaActionException("I couldn't find that software request among the ones you can see.");
        }

        return $r;
    }
}

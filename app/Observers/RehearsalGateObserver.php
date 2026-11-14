<?php

namespace App\Observers;

use App\Services\Impersonation\ImpersonationService;
use Illuminate\Database\Eloquent\Model;

/**
 * Records that stand in for "this person signed / approved" (a DigitalSignature, an ApprovalSnapshot) must
 * never be created in someone else's name by an Administrator who is only viewing as them. Creating one
 * flags the request as a Rehearsal (rolled back by EnforceImpersonation). Outside the rollback scope it
 * refuses instead of writing — this also covers signers with no PIN, which never reach verifyPin().
 */
abstract class RehearsalGateObserver
{
    public function creating(Model $record): void
    {
        $impersonation = app(ImpersonationService::class);

        if ($impersonation->rehearsalApplies() && ! $impersonation->enterRehearsal()) {
            throw new \RuntimeException('Signing and approving are not available while viewing as another user outside a rehearsal.');
        }
    }
}

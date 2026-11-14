<?php

namespace App\Observers;

use App\Models\DigitalSignature;
use App\Services\Impersonation\ImpersonationService;

/**
 * A signature record must never be created in someone else's name by an Administrator who is only
 * viewing as them. This covers signers with no PIN (which never reach DigitalSignatureService::verifyPin):
 * creating the record flags the request as a Rehearsal, and the request is rolled back.
 */
class DigitalSignatureObserver
{
    public function creating(DigitalSignature $signature): void
    {
        $impersonation = app(ImpersonationService::class);

        if ($impersonation->rehearsalApplies() && ! $impersonation->enterRehearsal()) {
            // No rollback scope (e.g. a signing step on a GET request): refuse rather than sign for real.
            throw new \RuntimeException('Signing is not available while viewing as another user outside a rehearsal.');
        }
    }
}

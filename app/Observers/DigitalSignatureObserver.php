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
        app(ImpersonationService::class)->enterRehearsal();
    }
}

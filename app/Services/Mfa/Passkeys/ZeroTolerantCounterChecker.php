<?php

namespace App\Services\Mfa\Passkeys;

use Webauthn\Counter\CounterChecker;
use Webauthn\CredentialRecord;
use Webauthn\Exception\CounterException;

/**
 * The library's default insists the new counter is greater than the stored one, which locks out authenticators
 * that always report 0 (common for platform passkeys). Accept 0 → 0; otherwise the counter must move forward.
 */
class ZeroTolerantCounterChecker implements CounterChecker
{
    public function check(CredentialRecord $credentialRecord, int $currentCounter): void
    {
        if ($currentCounter === 0 && $credentialRecord->counter === 0) {
            return;
        }

        if ($currentCounter <= $credentialRecord->counter) {
            throw CounterException::create($currentCounter, $credentialRecord->counter, 'Invalid counter.');
        }
    }
}

<?php

namespace App\Services\Delegation;

use App\Models\DelegationRequest;

/** Attaches the Special Order (tagged Issuance or uploaded scan) to a request. Implemented in Task 4. */
class SpecialOrderEvidence
{
    /** @param array<string,mixed> $so */
    public function attach(DelegationRequest $r, array $so): void
    {
        throw new \LogicException('Special Order evidence is implemented in Task 4.');
    }
}

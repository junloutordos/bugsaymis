<?php

namespace App\Services\IPCRV2\Rating;

use App\Models\User;

/** Who rates one row, why, and anything HR should look at. */
final readonly class RaterResolution
{
    /** @param  list<string>  $flags  no_rule, self_escalated, vacant_escalated, two_holders, no_rater */
    public function __construct(
        public ?User $rater,
        public string $reason,
        public array $flags = [],
    ) {
    }
}

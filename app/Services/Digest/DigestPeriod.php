<?php

namespace App\Services\Digest;

use Carbon\CarbonImmutable;

/** A closed reporting window. Dates are inclusive and expressed in Asia/Manila. */
final class DigestPeriod
{
    public function __construct(
        public readonly CarbonImmutable $start,
        public readonly CarbonImmutable $end,
        public readonly string $label,
    ) {}
}

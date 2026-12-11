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

    /** The weekday morning a digest for this period goes out: the first working day after it closes. */
    public function arrivalDay(): CarbonImmutable
    {
        $day = $this->end->addDay()->startOfDay();
        while ($day->isWeekend()) {
            $day = $day->addDay();
        }

        return $day;
    }
}

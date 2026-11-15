<?php

namespace App\Services\Atlas\Dyna;

/** Outcome of DynaAccess::decide(). `reason` is one of: disabled|not_employee|denied|admin|allowed|role|none. */
final class DynaAccessDecision
{
    public function __construct(
        public readonly bool $allowed,
        public readonly string $reason,
    ) {}
}

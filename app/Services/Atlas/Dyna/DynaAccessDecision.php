<?php

namespace App\Services\Atlas\Dyna;

/** Outcome of DynaAccess::decide(). `reason` is one of: disabled|not_employee|denied|admin|allowed|role|none. */
final class DynaAccessDecision
{
    public function __construct(
        public readonly bool $allowed,
        public readonly string $reason,
    ) {}

    /** Plain-language refusal shown to the person (empty when allowed). */
    public function message(): string
    {
        if ($this->allowed) {
            return '';
        }

        return $this->reason === 'disabled'
            ? 'Dyna is switched off right now.'
            : "Dyna isn't enabled for your account. Ask an administrator.";
    }
}

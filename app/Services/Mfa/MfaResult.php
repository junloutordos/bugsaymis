<?php

namespace App\Services\Mfa;

/** Outcome of a code check. reason: ok | invalid | replayed | locked | not_enrolled. */
final class MfaResult
{
    public function __construct(
        public readonly bool $ok,
        public readonly string $reason,
        public readonly ?int $retryAfter = null,
    ) {}

    public static function ok(): self
    {
        return new self(true, 'ok');
    }

    public static function fail(string $reason, ?int $retryAfter = null): self
    {
        return new self(false, $reason, $retryAfter);
    }
}

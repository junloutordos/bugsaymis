<?php

namespace App\Services\Mfa;

/** A passkey operation failed. `reason` is a short machine code; the message is safe to show a person. */
class PasskeyException extends \RuntimeException
{
    /**
     * @param  string  $reason  invalid | expired | duplicate | name | not_found | totp_required | none_registered | disabled
     */
    public function __construct(string $message, public readonly string $reason = 'invalid')
    {
        parent::__construct($message);
    }
}

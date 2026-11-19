<?php

namespace App\Services;

use App\Models\User;
use App\Services\Mfa\MfaResult;
use App\Services\Mfa\PasskeyService;
use Illuminate\Support\Facades\Cache;

/**
 * Passkey approval for signing. A successful passkey assertion becomes a short-lived grant (cache, bound to the user
 * and the session) that DigitalSignatureService consumes when the signing modal sends the sentinel "passkey" in
 * place of the PIN. One tap = one signature by default; bulk flows ask for up to MAX_USES.
 */
class SigningPasskeyService
{
    public const TTL_SECONDS = 90;
    public const BULK_TTL_SECONDS = 180;
    public const MAX_USES = 20;

    public function __construct(private PasskeyService $passkeys) {}

    /** @return array<string,mixed> request options for navigator.credentials.get() */
    public function options(User $user): array
    {
        return $this->passkeys->assertionOptions($user);
    }

    /** Verify the tap; on success store the grant. Does not touch the MFA step-up stamp. */
    public function verify(User $user, array $credential, int $uses = 1): MfaResult
    {
        $result = $this->passkeys->assert($user, $credential);
        if (! $result->ok) {
            return $result;
        }

        $uses = max(1, min(self::MAX_USES, $uses));
        $ttl = $uses > 1 ? self::BULK_TTL_SECONDS : self::TTL_SECONDS;
        Cache::put($this->key($user), ['uses' => $uses, 'exp' => now()->addSeconds($ttl)->getTimestamp()], $ttl);

        return $result;
    }

    /** Spend one use of the grant. False when there is none, it expired, is spent, or the user is not in passkey mode. */
    public function consume(User $user): bool
    {
        if (! $user->usesSigningPasskey()) {
            return false;
        }

        return (bool) Cache::lock($this->key($user).'.lock', 5)->block(5, function () use ($user) {
            $grant = Cache::get($this->key($user));
            if (! is_array($grant) || ($grant['exp'] ?? 0) < now()->getTimestamp() || ($grant['uses'] ?? 0) < 1) {
                Cache::forget($this->key($user));

                return false;
            }
            $grant['uses'] === 1
                ? Cache::forget($this->key($user))
                : Cache::put($this->key($user), ['uses' => $grant['uses'] - 1, 'exp' => $grant['exp']], max(1, $grant['exp'] - now()->getTimestamp()));

            return true;
        });
    }

    private function key(User $user): string
    {
        return 'sigpk.grant.'.$user->getKey().'.'.session()->getId();
    }
}

<?php

namespace App\Services;

use App\Models\User;
use App\Services\Mfa\MfaResult;
use App\Services\Mfa\PasskeyService;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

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
    /** Random token kept in the session; the grant is stored under it, so only the session that tapped can spend it. */
    private const SESSION_BIND = 'sigpk.bind';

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
        session()->put(self::SESSION_BIND, session(self::SESSION_BIND) ?: Str::random(32));
        $ttl = $uses > 1 ? self::BULK_TTL_SECONDS : self::TTL_SECONDS;
        Cache::put($this->key($user), ['uses' => $uses, 'exp' => now()->addSeconds($ttl)->getTimestamp()], $ttl);

        return $result;
    }

    /**
     * Spend one use of the grant. One tap approves one HTTP request: controllers check the signer more than once
     * inside a request (check before the state change, again when signing; bulk endpoints once per item), so after
     * the first successful spend the rest of THIS request's checks for this user pass without spending more.
     * False when there is no grant, it expired or is spent, the user is not in passkey mode, or the lock times out.
     */
    public function consume(User $user): bool
    {
        if (! $user->usesSigningPasskey()) {
            return false;
        }

        $covered = 'sigpk.covered.'.$user->getKey();
        if (request()->attributes->get($covered)) {
            return true; // lives on the request object, so it never outlives the request
        }

        try {
            $spent = (bool) Cache::lock($this->key($user).'.lock', 5)->block(5, function () use ($user) {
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
        } catch (LockTimeoutException) {
            return false;
        }

        if ($spent) {
            request()->attributes->set($covered, true);
            app(\App\Services\Signature\SignatureEventRecorder::class)->authorised($user, 'passkey');
        }

        return $spent;
    }

    private function key(User $user): string
    {
        return 'sigpk.grant.'.$user->getKey().'.'.(session(self::SESSION_BIND) ?: 'none');
    }
}

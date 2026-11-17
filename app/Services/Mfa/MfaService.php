<?php

namespace App\Services\Mfa;

use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\RateLimiter;
use PragmaRX\Google2FA\Google2FA;
use SimpleSoftwareIO\QrCode\Facades\QrCode;

/**
 * TOTP (RFC 6238) second factor: enrolment, code checks with replay + lockout
 * protection, and single-use recovery codes.
 */
class MfaService
{
    private const RECOVERY_CODE_COUNT = 10;

    private Google2FA $g2fa;

    public function __construct()
    {
        $this->g2fa = new Google2FA();
        $this->g2fa->setWindow(1);
    }

    /** Start enrolment: store an UNCONFIRMED secret and hand back what the wizard needs. */
    public function beginEnrollment(User $user): array
    {
        $secret = $this->g2fa->generateSecretKey(32);

        $user->forceFill([
            'two_factor_secret' => $secret,
            'two_factor_confirmed_at' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_last_step' => null,
        ])->save();

        $issuer = config('mfa.issuer');
        $uri = 'otpauth://totp/'.rawurlencode($issuer.':'.$user->email)
            .'?secret='.$secret
            .'&issuer='.rawurlencode($issuer)
            .'&algorithm=SHA1&digits=6&period=30';

        return [
            'secret' => $secret,
            'otpauth_uri' => $uri,
            'qr_svg' => (string) QrCode::format('svg')->size(220)->margin(1)->generate($uri),
        ];
    }

    /**
     * Confirm the first code. Returns the plaintext recovery codes (shown once)
     * or false when the code is wrong / enrolment was never started.
     *
     * @return array<int,string>|false
     */
    public function confirmEnrollment(User $user, string $code): array|false
    {
        if (empty($user->two_factor_secret) || $user->hasMfaEnabled()) {
            return false;
        }

        if (RateLimiter::tooManyAttempts($this->limiterKey($user), (int) config('mfa.lockout_attempts'))) {
            return false;
        }

        $step = $this->matchStep($user, $code);
        if ($step === false) {
            RateLimiter::hit($this->limiterKey($user), $this->lockoutSeconds());

            return false;
        }

        RateLimiter::clear($this->limiterKey($user));
        $plain = $this->newRecoveryCodes();

        $user->forceFill([
            'two_factor_confirmed_at' => now(),
            'two_factor_last_step' => $step,
            'two_factor_recovery_codes' => array_map(fn ($c) => $this->hashRecoveryCode($c), $plain),
        ])->save();

        $this->audit('mfa.enrolled', $user);

        return $plain;
    }

    public function verify(User $user, string $code): MfaResult
    {
        if (! $user->hasMfaEnabled() || empty($user->two_factor_secret)) {
            return MfaResult::fail('not_enrolled');
        }

        if ($locked = $this->lockedResult($user)) {
            return $locked;
        }

        $step = $this->matchStep($user, $code);
        if ($step !== false) {
            RateLimiter::clear($this->limiterKey($user));
            $user->forceFill(['two_factor_last_step' => $step])->save();
            $this->audit('mfa.challenge_passed', $user);

            return MfaResult::ok();
        }

        $reason = $this->isReplay($user, $code) ? 'replayed' : 'invalid';

        return $this->recordFailure($user, $reason);
    }

    public function verifyRecoveryCode(User $user, string $code): MfaResult
    {
        if (! $user->hasMfaEnabled()) {
            return MfaResult::fail('not_enrolled');
        }

        if ($locked = $this->lockedResult($user)) {
            return $locked;
        }

        $candidate = $this->hashRecoveryCode($code);
        $stored = $user->two_factor_recovery_codes ?? [];

        foreach ($stored as $i => $hash) {
            if (hash_equals($hash, $candidate)) {
                unset($stored[$i]);
                $user->forceFill(['two_factor_recovery_codes' => array_values($stored)])->save();
                RateLimiter::clear($this->limiterKey($user));
                $this->audit('mfa.recovery_used', $user, ['remaining' => count($stored)]);

                return MfaResult::ok();
            }
        }

        return $this->recordFailure($user, 'invalid');
    }

    /** @return array<int,string> plaintext codes, shown once */
    public function regenerateRecoveryCodes(User $user): array
    {
        $plain = $this->newRecoveryCodes();
        $user->forceFill([
            'two_factor_recovery_codes' => array_map(fn ($c) => $this->hashRecoveryCode($c), $plain),
        ])->save();
        $this->audit('mfa.codes_regenerated', $user);

        return $plain;
    }

    public function recoveryCodesRemaining(User $user): int
    {
        return count($user->two_factor_recovery_codes ?? []);
    }

    /** Wipe all MFA state (admin reset / break-glass). Callers write their own audit row. */
    public function reset(User $user): void
    {
        $user->forceFill([
            'two_factor_secret' => null,
            'two_factor_confirmed_at' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_last_step' => null,
        ])->save();

        RateLimiter::clear($this->limiterKey($user));
    }

    // ─── internals ───────────────────────────────────────────────────────────

    /** @return int|false the matched time step when the code is valid and newer than the last one used */
    private function matchStep(User $user, string $code): int|false
    {
        $digits = preg_replace('/\D/', '', $code);
        if (strlen($digits) !== 6 || empty($user->two_factor_secret)) {
            return false;
        }

        return $this->g2fa->verifyKeyNewer($user->two_factor_secret, $digits, (int) ($user->two_factor_last_step ?? 0));
    }

    private function isReplay(User $user, string $code): bool
    {
        $digits = preg_replace('/\D/', '', $code);
        if (strlen($digits) !== 6) {
            return false;
        }

        return $this->g2fa->verifyKey($user->two_factor_secret, $digits) !== false;
    }

    private function recordFailure(User $user, string $reason): MfaResult
    {
        $this->hitFailure($user);
        $this->audit('mfa.challenge_failed', $user, ['reason' => $reason]);

        return MfaResult::fail($reason);
    }

    /** Count one failed second-factor attempt (code or passkey share the same allowance) and audit a lockout. */
    public function hitFailure(User $user): void
    {
        RateLimiter::hit($this->limiterKey($user), $this->lockoutSeconds());

        if (RateLimiter::tooManyAttempts($this->limiterKey($user), (int) config('mfa.lockout_attempts'))) {
            $this->audit('mfa.lockout', $user);
        }
    }

    public function clearFailures(User $user): void
    {
        RateLimiter::clear($this->limiterKey($user));
    }

    /** A "locked" result while the user is inside a lockout, otherwise null. */
    public function lockedResult(User $user): ?MfaResult
    {
        if (RateLimiter::tooManyAttempts($this->limiterKey($user), (int) config('mfa.lockout_attempts'))) {
            return MfaResult::fail('locked', RateLimiter::availableIn($this->limiterKey($user)));
        }

        return null;
    }

    private function limiterKey(User $user): string
    {
        return 'mfa:'.$user->getKey();
    }

    private function lockoutSeconds(): int
    {
        return (int) config('mfa.lockout_minutes') * 60;
    }

    /** @return array<int,string> e.g. "K7QD2-M9XPA" */
    private function newRecoveryCodes(): array
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $codes = [];
        for ($i = 0; $i < self::RECOVERY_CODE_COUNT; $i++) {
            $raw = '';
            for ($j = 0; $j < 10; $j++) {
                $raw .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
            $codes[] = substr($raw, 0, 5).'-'.substr($raw, 5);
        }

        return $codes;
    }

    /** Keyed hash of the normalised code (high-entropy, so a fast HMAC is appropriate). */
    private function hashRecoveryCode(string $code): string
    {
        $normalised = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code));

        return hash_hmac('sha256', $normalised, (string) config('app.key'));
    }

    private function audit(string $action, User $user, array $new = []): void
    {
        try {
            AuditLogger::log([
                'action' => $action,
                'auditable_type' => User::class,
                'auditable_id' => $user->getKey(),
                'new_values' => $new ?: null,
            ]);
        } catch (\Throwable $e) {
            \Log::warning('MFA audit failed: '.$e->getMessage());
        }
    }
}

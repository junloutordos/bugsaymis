<?php

namespace App\Services;

use App\Mail\SignatureProofCodeMail;
use App\Models\User;
use App\Services\Mfa\MfaPolicy;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * Guards the digital-signature PIN and image. Changing either needs fresh proof of identity (an authenticator
 * step-up for people with two-step sign-in, an emailed code for everyone else) and, when a PIN already exists,
 * that PIN. Locked users cannot sign anywhere until they unlock with fresh proof.
 */
class SignatureCredentialService
{
    public const SESSION_PROOF = 'sigcred_proof_at';
    public const PROOF_MINUTES = 10;
    private const CODE_TRIES = 5;

    public function __construct(private readonly DigitalSignatureService $signatures, private readonly MfaPolicy $mfa) {}

    /** 'mfa' = authenticator/passkey step-up, 'email' = emailed code. */
    public function proofKind(User $user): string
    {
        return $this->mfa->mustChallenge($user) ? 'mfa' : 'email';
    }

    public function hasFreshProof(User $user, Request $request): bool
    {
        $key = $this->proofKind($user) === 'mfa' ? \App\Http\Middleware\EnsureMfa::SESSION_FRESH : self::SESSION_PROOF;
        $minutes = $this->proofKind($user) === 'mfa' ? (int) config('mfa.step_up_minutes') : self::PROOF_MINUTES;
        $stamp = $request->session()->get($key);

        return (bool) ($stamp && Carbon::parse($stamp)->gt(now()->subMinutes($minutes)));
    }

    /** Email a one-time code (10 minutes, single use, at most one send per minute). */
    public function sendEmailCode(User $user): void
    {
        $throttle = 'sigcred-send:'.$user->id;
        if (RateLimiter::tooManyAttempts($throttle, 1)) {
            throw ValidationException::withMessages(['code' => 'A code was just sent. Wait a minute before asking for another.']);
        }
        RateLimiter::hit($throttle, 60);

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        Cache::put('sigcred.code.'.$user->id, ['hash' => Hash::make($code), 'tries' => 0], now()->addMinutes(self::PROOF_MINUTES));

        Mail::to($user->email)->send(new SignatureProofCodeMail($user, $code));
    }

    public function verifyEmailCode(User $user, string $code, Request $request): bool
    {
        $key = 'sigcred.code.'.$user->id;
        $entry = Cache::get($key);
        if (! $entry) {
            return false;
        }
        $entry['tries']++;
        if ($entry['tries'] > self::CODE_TRIES) {
            Cache::forget($key);

            return false;
        }
        if (! Hash::check($code, $entry['hash'])) {
            Cache::put($key, $entry, now()->addMinutes(self::PROOF_MINUTES));
            if ($entry['tries'] >= self::CODE_TRIES) {
                Cache::forget($key); // the fifth miss ends it
            }

            return false;
        }

        Cache::forget($key);
        $request->session()->put(self::SESSION_PROOF, now()->toIso8601String());

        return true;
    }

    /** Current PIN, only when one exists. Shares the signing PIN lockout (5 attempts / 15 minutes). */
    public function assertCurrentPin(User $user, ?string $pin): void
    {
        if (empty($user->signature_pin)) {
            return;
        }
        if (empty($pin) || ! $this->signatures->verifyPin($user, $pin)) {
            throw ValidationException::withMessages(['current_pin' => 'Your current signature PIN is incorrect.']);
        }
    }

    public function isLocked(User $user): bool
    {
        return $user->signature_locked_at !== null;
    }
}

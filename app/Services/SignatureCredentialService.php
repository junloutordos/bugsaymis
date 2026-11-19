<?php

namespace App\Services;

use App\Mail\SignatureCredentialChangedMail;
use App\Mail\SignatureProofCodeMail;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\Mfa\MfaPolicy;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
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

    /** Plain-language labels (also the Signature page's "Recent changes"). */
    public const LABELS = [
        'signature.pin_set' => 'Signature PIN set',
        'signature.pin_changed' => 'Signature PIN changed',
        'signature.image_replaced' => 'Signature image replaced',
        'signature.image_removed' => 'Signature image removed',
        'signature.locked' => 'Signing locked',
        'signature.unlocked' => 'Signing unlocked',
        'signature.admin_reset' => 'Credentials reset by an administrator',
        'signature.passkey_enabled' => 'Passkey signing turned on',
        'signature.passkey_disabled' => 'Passkey signing turned off',
    ];

    /** Actions that change the credentials themselves (stamp "last changed"). */
    private const CHANGES = ['signature.pin_set', 'signature.pin_changed', 'signature.image_replaced', 'signature.image_removed', 'signature.admin_reset', 'signature.passkey_enabled'];

    /**
     * Audit it, stamp "last changed", and tell the owner: a mandatory bell notice plus an email with a signed
     * "This wasn't me" link that locks their signing. Never carries a PIN or code.
     */
    public function recordChange(User $user, string $action, array $meta = [], ?User $actor = null): void
    {
        AuditLogger::log(array_filter([
            'action' => $action,
            'user_id' => $actor?->getKey(),
            'auditable_type' => User::class,
            'auditable_id' => $user->getKey(),
            'new_values' => $meta ?: null,
        ], fn ($v) => $v !== null));

        if (in_array($action, self::CHANGES, true)) {
            $user->forceFill(['signature_credentials_changed_at' => now()])->save();
        }

        $label = self::LABELS[$action] ?? $action;
        NotificationService::notifyUser($user, 'Signature Security', 'Digital signature', $label, url('/profile/signature'));

        if ($user->email) {
            try {
                Mail::to($user->email)->send(new SignatureCredentialChangedMail(
                    $user, $label, in_array($action, ['signature.locked', 'signature.unlocked'], true) ? null : $this->lockUrl($user), now()->timezone('Asia/Manila')->format('M j, Y · g:i A'),
                    request()->ip(), $actor && $actor->getKey() !== $user->getKey() ? $actor->name : null,
                ));
            } catch (\Throwable $e) {
                logger()->error('Signature credential email failed', ['user_id' => $user->id, 'error' => $e->getMessage()]);
            }
        }
    }

    public function lockUrl(User $user): string
    {
        return URL::temporarySignedRoute('signature.lock', now()->addDays(7), ['user' => $user->id]);
    }

    public function lock(User $user, ?User $actor = null): void
    {
        if ($this->isLocked($user)) {
            return;
        }
        $user->forceFill(['signature_locked_at' => now()])->save();
        $this->recordChange($user, 'signature.locked', [], $actor);
    }

    public function unlock(User $user): void
    {
        $user->forceFill(['signature_locked_at' => null])->save();
        $this->recordChange($user, 'signature.unlocked');
    }

    /** Administrator only (the controller checks): clears PIN, image reference and lock. Old image files are kept. */
    public function adminReset(User $target, User $admin): void
    {
        $target->forceFill(['signature_pin' => null, 'electronic_signature' => null, 'signature_locked_at' => null, 'signature_passkey_enabled' => false])->save();
        $this->recordChange($target, 'signature.admin_reset', ['by' => $admin->name], $admin);
    }

    /** @return list<array{id:int,label:string,at:string,ip:?string,device:string}> */
    public function activityFor(User $user, int $limit = 8): array
    {
        return AuditLog::where('auditable_type', User::class)->where('auditable_id', $user->id)
            ->whereIn('action', array_keys(self::LABELS))->orderByDesc('id')->limit($limit)->get()
            ->map(fn ($a) => [
                'id' => $a->id, 'label' => self::LABELS[$a->action], 'at' => $a->created_at->toIso8601String(),
                'ip' => $a->ip_address, 'device' => $this->device((string) $a->user_agent),
            ])->all();
    }

    private function device(string $ua): string
    {
        $browser = match (true) {
            str_contains($ua, 'Edg/') => 'Edge', str_contains($ua, 'Firefox/') => 'Firefox',
            str_contains($ua, 'Chrome/') => 'Chrome', str_contains($ua, 'Safari/') => 'Safari', default => 'Browser',
        };
        $os = match (true) {
            str_contains($ua, 'iPhone') || str_contains($ua, 'iPad') => 'iOS', str_contains($ua, 'Android') => 'Android',
            str_contains($ua, 'Mac OS') => 'Mac', str_contains($ua, 'Windows') => 'Windows', str_contains($ua, 'Linux') => 'Linux', default => '',
        };

        return trim($browser.($os ? ' on '.$os : ''));
    }
}

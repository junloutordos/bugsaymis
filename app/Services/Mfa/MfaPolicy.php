<?php

namespace App\Services\Mfa;

use App\Models\MfaPolicyRow;
use App\Models\User;
use App\Services\AuditLogger;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/**
 * Campus-wide MFA enforcement schedule + per-user exemptions.
 *
 * States derive from `enforce_at`: null → voluntary, future → announced, past → enforced.
 */
class MfaPolicy
{
    public const VOLUNTARY = 'voluntary';

    public const ANNOUNCED = 'announced';

    public const ENFORCED = 'enforced';

    private const CACHE_KEY = 'mfa.enforce_at';

    public function state(): string
    {
        $at = $this->enforceAt();

        return match (true) {
            $at === null => self::VOLUNTARY,
            $at->isFuture() => self::ANNOUNCED,
            default => self::ENFORCED,
        };
    }

    public function enforceAt(): ?CarbonImmutable
    {
        // Read on every authenticated request, so cache it briefly (busted by setEnforceAt) and never insert from here.
        $raw = Cache::remember(
            self::CACHE_KEY,
            60,
            fn () => MfaPolicyRow::query()->first()?->enforce_at?->toIso8601String() ?? ''
        );

        return $raw === '' ? null : CarbonImmutable::parse($raw);
    }

    public function daysUntilEnforcement(): ?int
    {
        $at = $this->enforceAt();

        if ($at === null) {
            return null;
        }

        return $at->isPast() ? 0 : (int) ceil(now()->diffInSeconds($at, false) / 86400);
    }

    public function setEnforceAt(?CarbonInterface $at, User $actor): void
    {
        $row = MfaPolicyRow::current();
        $old = $row->enforce_at?->toIso8601String();

        $row->enforce_at = $at;
        $row->updated_by = $actor->getKey();
        // Moving the date into the future (or clearing it) re-arms the Dyna token cutover.
        if ($at === null || $at->isFuture()) {
            $row->cutover_at = null;
        }
        $row->save();
        Cache::forget(self::CACHE_KEY);

        $this->audit('mfa.policy_updated', $actor, [
            'from' => $old,
            'to' => $at?->toIso8601String(),
        ]);
    }

    public function isExempt(User $user): bool
    {
        // A guarded role can never be exempt, even if the exemption was granted before they got that role.
        return $user->mfa_exempt_until !== null
            && $user->mfa_exempt_until->copy()->endOfDay()->isFuture()
            && $this->canBeExempted($user);
    }

    public function canBeExempted(User $user): bool
    {
        return ! $user->isSuperAdmin() && ! $user->hasAnyRole(config('mfa.non_exemptible_roles'));
    }

    public function grantExemption(User $target, string $reason, ?CarbonInterface $until, User $actor): void
    {
        if (! $this->canBeExempted($target)) {
            throw new AuthorizationException('This role cannot be exempted from MFA.');
        }

        $reason = trim($reason);
        if (mb_strlen($reason) < 10) {
            throw ValidationException::withMessages(['reason' => 'Give a reason of at least 10 characters.']);
        }

        $until ??= now()->addDays((int) config('mfa.exemption_default_days'));

        $target->forceFill([
            'mfa_exempt_until' => $until->toDateString(),
            'mfa_exempt_reason' => mb_substr($reason, 0, 255),
            'mfa_exempt_by' => $actor->getKey(),
        ])->save();

        $this->audit('mfa.exemption_granted', $target, ['until' => $until->toDateString(), 'reason' => $reason], $actor);
    }

    public function revokeExemption(User $target, User $actor): void
    {
        $target->forceFill([
            'mfa_exempt_until' => null,
            'mfa_exempt_reason' => null,
            'mfa_exempt_by' => null,
        ])->save();

        $this->audit('mfa.exemption_revoked', $target, [], $actor);
    }

    /** Must set up MFA now: an employee, not enrolled, not exempt, and enforcement has started. */
    public function mustEnroll(User $user): bool
    {
        return $this->state() === self::ENFORCED
            && $user->isEmployeeAccount()
            && ! $user->hasMfaEnabled()
            && ! $this->isExempt($user);
    }

    /**
     * Must add a passkey now: passkeys are on, their role is on the required list, they already have TOTP (it comes first)
     * and no passkey yet. Using a passkey is never forced, only having one.
     */
    public function mustRegisterPasskey(User $user): bool
    {
        $roles = (array) config('mfa.passkeys.required_roles');

        return (bool) config('mfa.passkeys.enabled')
            && $roles !== []
            && $user->isEmployeeAccount()
            && $user->hasMfaEnabled()
            && $user->hasAnyRole($roles)
            && ! $user->passkeys()->exists();
    }

    /** Must prove a code: anyone enrolled stays enforced, even if exempt or before the date. */
    public function mustChallenge(User $user): bool
    {
        return $user->hasMfaEnabled() && $user->isEmployeeAccount();
    }

    private function audit(string $action, User $subject, array $new = [], ?User $actor = null): void
    {
        try {
            AuditLogger::log(array_filter([
                'action' => $action,
                'user_id' => $actor?->getKey(),
                'auditable_type' => User::class,
                'auditable_id' => $subject->getKey(),
                'new_values' => $new ?: null,
            ], fn ($v) => $v !== null));
        } catch (\Throwable $e) {
            \Log::warning('MFA audit failed: '.$e->getMessage());
        }
    }
}

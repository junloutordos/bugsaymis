<?php

namespace App\Services\Mfa;

use App\Models\MfaTrustedDevice;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * "Trust this device for N days": a random token in an HttpOnly cookie; only its
 * SHA-256 is stored, and it is only honoured for the user it was issued to.
 */
class TrustedDeviceService
{
    public const COOKIE = 'atlas_mfa_td';

    public function trust(User $user, Request $request): Cookie
    {
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $days = (int) config('mfa.trust_days');

        MfaTrustedDevice::create([
            'user_id' => $user->getKey(),
            'token_hash' => hash('sha256', $token),
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 255),
            'ip' => $request->ip(),
            'last_used_at' => now(),
            'expires_at' => now()->addDays($days),
        ]);

        $this->audit('mfa.device_trusted', $user);

        return new Cookie(
            self::COOKIE,
            $token,
            now()->addDays($days)->getTimestamp(),
            '/',
            null,
            $request->isSecure(),
            true,
            false,
            Cookie::SAMESITE_LAX,
        );
    }

    public function isTrusted(User $user, Request $request): bool
    {
        $device = $this->currentDevice($request);

        if (! $device || $device->user_id !== $user->getKey() || $device->expires_at->isPast()) {
            return false;
        }

        $device->forceFill(['last_used_at' => now()])->save();

        return true;
    }

    public function revoke(User $user, int $deviceId): void
    {
        $deleted = MfaTrustedDevice::where('user_id', $user->getKey())->whereKey($deviceId)->delete();

        if ($deleted) {
            $this->audit('mfa.device_revoked', $user);
        }
    }

    public function revokeAll(User $user): void
    {
        if (MfaTrustedDevice::where('user_id', $user->getKey())->delete()) {
            $this->audit('mfa.device_revoked', $user, ['all' => true]);
        }
    }

    /** @return Collection<int,array{id:int,label:string,ip:?string,last_used_at:?string,expires_at:string,is_current:bool}> */
    public function list(User $user, Request $request): Collection
    {
        $currentId = $this->currentDevice($request)?->id;

        return MfaTrustedDevice::where('user_id', $user->getKey())
            ->where('expires_at', '>', now())
            ->orderByDesc('last_used_at')
            ->get()
            ->map(fn (MfaTrustedDevice $d) => [
                'id' => $d->id,
                'label' => $this->label((string) $d->user_agent),
                'ip' => $d->ip,
                'last_used_at' => $d->last_used_at?->toIso8601String(),
                'expires_at' => $d->expires_at->toIso8601String(),
                'is_current' => $d->id === $currentId,
            ]);
    }

    private function currentDevice(Request $request): ?MfaTrustedDevice
    {
        $token = $request->cookies->get(self::COOKIE);

        if (! is_string($token) || $token === '') {
            return null;
        }

        return MfaTrustedDevice::where('token_hash', hash('sha256', $token))->first();
    }

    private function label(string $ua): string
    {
        $browser = match (true) {
            str_contains($ua, 'Edg/') => 'Edge',
            str_contains($ua, 'OPR/') || str_contains($ua, 'Opera') => 'Opera',
            str_contains($ua, 'Firefox/') => 'Firefox',
            str_contains($ua, 'Chrome/') || str_contains($ua, 'CriOS') => 'Chrome',
            str_contains($ua, 'Safari/') => 'Safari',
            default => 'Browser',
        };

        $os = match (true) {
            str_contains($ua, 'Android') => 'Android',
            str_contains($ua, 'iPhone') || str_contains($ua, 'iPad') => 'iOS',
            str_contains($ua, 'Windows') => 'Windows',
            str_contains($ua, 'Mac OS X') || str_contains($ua, 'Macintosh') => 'Mac',
            str_contains($ua, 'Linux') => 'Linux',
            default => 'unknown device',
        };

        return "$browser on $os";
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

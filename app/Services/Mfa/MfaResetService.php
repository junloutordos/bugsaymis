<?php

namespace App\Services\Mfa;

use App\Mail\MfaResetMail;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\Mail;

/** Admin / break-glass reset: wipes MFA, signs out every trusted browser and API token, audits, tells the person. */
class MfaResetService
{
    public function __construct(private MfaService $mfa, private TrustedDeviceService $devices) {}

    public function reset(User $target, string $reason, ?User $actor = null): void
    {
        $this->mfa->reset($target);
        $this->devices->revokeAll($target);
        $target->passkeys()->delete();
        $target->forceFill(['signature_passkey_enabled' => false])->save(); // passkey signing needs a passkey; turning it back on needs a new test tap
        // Ends any "remember me" cookie, so a stolen one cannot walk the person into re-enrolling their own authenticator.
        $target->forceFill(['remember_token' => \Illuminate\Support\Str::random(60)])->save();
        $target->tokens()->delete();

        AuditLogger::log([
            'user_id' => $actor?->getKey(),
            'action' => 'mfa.admin_reset',
            'auditable_type' => User::class,
            'auditable_id' => $target->getKey(),
            'new_values' => ['reason' => $reason, 'by' => $actor?->name ?? 'break-glass command'],
        ]);

        try {
            Mail::to($target->email)->send(new MfaResetMail($target, $actor?->name));
        } catch (\Throwable $e) {
            \Log::warning('MFA reset notice not sent: '.$e->getMessage());
        }
    }
}

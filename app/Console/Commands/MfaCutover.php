<?php

namespace App\Console\Commands;

use App\Models\MfaPolicyRow;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Mfa\MfaPolicy;
use Illuminate\Console\Command;
use Laravel\Sanctum\PersonalAccessToken;

class MfaCutover extends Command
{
    protected $signature = 'mfa:cutover';

    protected $description = 'Once two-step sign-in is required, sign every Dyna token out once so each person signs in again with a code';

    public function handle(MfaPolicy $policy): int
    {
        $row = MfaPolicyRow::query()->first();

        if (! $row || $policy->state() !== MfaPolicy::ENFORCED || $row->cutover_at !== null) {
            return self::SUCCESS;
        }

        $revoked = PersonalAccessToken::where('tokenable_type', User::class)
            ->where('abilities', 'like', '%"dyna"%')
            ->delete();

        $row->forceFill(['cutover_at' => now()])->save();

        AuditLogger::log([
            'action' => 'mfa.dyna_cutover',
            'auditable_type' => MfaPolicyRow::class,
            'auditable_id' => $row->id,
            'new_values' => ['tokens_revoked' => $revoked],
        ]);

        $this->info("Revoked {$revoked} Dyna sign-in(s).");

        return self::SUCCESS;
    }
}

<?php

namespace App\Console\Commands;

use App\Services\ResidenceHall\ClinicReferralService;
use Illuminate\Console\Command;

/**
 * SWR-2026-0017 — runs daily at 08:00 (routes/console.php). Tells each Clinic Nurse about the pending
 * referrals from the night before, reminds her the next morning, and on the third morning tells the
 * Dormitory Manager that a referral is still unacknowledged. Notifications carry counts only.
 */
class SendClinicReferralNotices extends Command
{
    protected $signature = 'rh:send-clinic-referral-notices';
    protected $description = 'Notify Clinic Nurses of pending dormer clinic referrals (reminder and escalation included)';

    public function handle(ClinicReferralService $service): int
    {
        $n = $service->sendDueNotices();

        $this->info("Notified: {$n['notified']}, reminded: {$n['reminded']}, escalated: {$n['escalated']}.");

        return self::SUCCESS;
    }
}

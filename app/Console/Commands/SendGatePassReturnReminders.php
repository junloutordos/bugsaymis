<?php

namespace App\Console\Commands;

use App\Mail\GatePassReturnSummaryMail;
use App\Models\HR\GatePassReturnReminder;
use App\Models\User;
use App\Services\HR\GatePassReturnReminderService;
use App\Services\HR\GatePassReturnService;
use App\Services\HR\GatePassReturnSettings;
use App\Services\NotificationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;

/** Daily: automatic reminders (every 3 days) and, on the 1st, HR's summary of last month. Both off by default. */
class SendGatePassReturnReminders extends Command
{
    private const EVERY_DAYS = 3;

    protected $signature = 'gatepass:return-reminders';

    protected $description = 'Remind employees about unreturned gate passes and send HR the month-end summary';

    public function handle(GatePassReturnSettings $settings, GatePassReturnService $returns, GatePassReturnReminderService $reminders): int
    {
        $config = $settings->all();

        if ($config['auto_reminders'] && $config['tracking_from']) {
            $today = now()->toDateString();
            $recent = GatePassReturnReminder::whereIn('kind', ['manual', 'auto'])
                ->whereDate('sent_on', '>', now()->subDays(self::EVERY_DAYS)->toDateString())
                ->pluck('user_id');
            $due = $returns->outstanding($config['tracking_from'], $today)
                ->where('overdue', true)->pluck('user_id')->unique()->diff($recent);

            $result = $reminders->send($due->values()->all(), $config['tracking_from'], $today, null, 'auto');
            $this->info("Reminders sent: {$result['sent']}");
        }

        if ($config['month_end_summary'] && now()->day === 1) {
            $this->sendSummary($returns);
        }

        return self::SUCCESS;
    }

    private function sendSummary(GatePassReturnService $returns): void
    {
        $last = now()->subMonthNoOverflow();
        $from = $last->copy()->startOfMonth()->toDateString();
        $to = $last->copy()->endOfMonth()->toDateString();
        $stats = $returns->report(['from' => $from, 'to' => $to])['stats'];
        $url = route('gatepass.returns.index', ['from' => $from, 'to' => $to]);

        // Holders of the permission through an HR role; holding it only as Administrator doesn't count.
        $recipients = User::whereHas('roles', fn ($r) => $r->where('name', '<>', 'Administrator')
            ->whereHas('permissions', fn ($p) => $p->where('name', 'hr.gatepass.returns.manage')))
            ->where('status', '<>', 'inactive')->get();

        foreach ($recipients as $user) {
            NotificationService::notifyUser($user, 'Gate Pass', $last->format('F Y'), "{$stats['passes']} unreturned gate pass(es)", $url);
            if ($user->email) {
                Mail::to($user->email)->queue(new GatePassReturnSummaryMail($user, $last->format('F Y'), $stats, $url));
            }
        }
    }
}

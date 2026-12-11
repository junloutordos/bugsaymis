<?php

namespace App\Services\HR;

use App\Mail\GatePassReturnReminderMail;
use App\Models\HR\GatePassReturnReminder;
use App\Models\User;
use App\Services\NotificationService;
use Illuminate\Support\Facades\Mail;

/**
 * Tells employees which gate passes they still owe HR: one message each (email + bell), listing every
 * overdue pass, at most once a day. Every send is logged in gatepass_return_reminders.
 */
class GatePassReturnReminderService
{
    public function __construct(private GatePassReturnService $returns) {}

    /** @return array{sent: int, skipped: int} */
    public function send(array $userIds, string $from, string $to, ?int $sentBy, string $kind): array
    {
        $result = ['sent' => 0, 'skipped' => 0];
        $overdue = $this->returns->outstanding($from, $to, $userIds)->where('overdue', true)->groupBy('user_id');
        $users = User::whereIn('id', $userIds)->get();

        foreach ($users as $user) {
            $passes = $overdue->get($user->id);
            if (! $passes || $this->sentToday($user->id, ['manual', 'auto'])) {
                $result['skipped']++;
                continue;
            }

            $this->log($user->id, $passes->pluck('gatepass_id')->all(), $sentBy, $kind);
            $this->bell($user, $passes->count(), 'Please return it to HR');

            if ($user->email) {
                try {
                    Mail::to($user->email)->queue(new GatePassReturnReminderMail($user, $passes->values()->all()));
                } catch (\Throwable $e) {
                    report($e);
                }
            }
            $result['sent']++;
        }

        return $result;
    }

    /** A bell notice when a DTR print was held, once a day. */
    public function noticeBlockedPrint(User $user, array $gatepassIds, ?int $viewerId): void
    {
        if ($this->sentToday($user->id, ['blocked_print'])) {
            return;
        }

        $this->log($user->id, $gatepassIds, $viewerId, 'blocked_print');
        $this->bell($user, count($gatepassIds), 'Your DTR cannot be printed until it is returned to HR');
    }

    private function sentToday(int $userId, array $kinds): bool
    {
        return GatePassReturnReminder::where('user_id', $userId)->whereIn('kind', $kinds)
            ->whereDate('sent_on', now()->toDateString())->exists();
    }

    private function log(int $userId, array $gatepassIds, ?int $sentBy, string $kind): void
    {
        GatePassReturnReminder::create([
            'user_id' => $userId, 'sent_by' => $sentBy, 'kind' => $kind,
            'gatepass_ids' => array_values($gatepassIds), 'sent_on' => now()->toDateString(),
        ]);
    }

    private function bell(User $user, int $count, string $message): void
    {
        NotificationService::notifyUser(
            $user,
            'Gate Pass',
            $count.' unreturned gate pass'.($count === 1 ? '' : 'es'),
            $message,
            route('gatepass.index'),
        );
    }
}

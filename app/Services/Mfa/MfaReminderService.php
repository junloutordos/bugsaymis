<?php

namespace App\Services\Mfa;

use App\Jobs\SendMfaReminders;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Database\Eloquent\Builder;

class MfaReminderService
{
    private const MIN_HOURS_BETWEEN = 20;

    private const CHUNK = 50;

    /** Active employees who haven't set up MFA and aren't currently exempt. */
    public function eligible(): Builder
    {
        return User::employees()
            ->where('status', '<>', 'inactive')
            ->whereNull('two_factor_confirmed_at')
            ->whereNotNull('email')
            ->where(fn ($q) => $q->whereNull('mfa_exempt_until')->orWhereDate('mfa_exempt_until', '<', today()));
    }

    /**
     * Queue reminders. Returns how many were queued and how many were skipped for being reminded recently.
     *
     * @param  array<int,int>|null  $userIds  null = everyone eligible
     * @return array{queued:int,skipped:int}
     */
    public function send(?array $userIds, User $actor): array
    {
        $query = $this->eligible();
        if ($userIds !== null) {
            $query->whereIn('id', $userIds);
        }

        $candidates = $query->get(['id', 'mfa_last_reminded_at']);
        $due = $candidates->filter(fn ($u) => $u->mfa_last_reminded_at === null || $u->mfa_last_reminded_at->lt(now()->subHours(self::MIN_HOURS_BETWEEN)));

        foreach ($due->pluck('id')->chunk(self::CHUNK) as $chunk) {
            SendMfaReminders::dispatch($chunk->values()->all());
        }

        $result = ['queued' => $due->count(), 'skipped' => $candidates->count() - $due->count()];

        AuditLogger::log([
            'user_id' => $actor->getKey(),
            'action' => 'mfa.reminder_sent',
            'auditable_type' => User::class,
            'auditable_id' => $actor->getKey(),
            'new_values' => $result + ['scope' => $userIds === null ? 'all' : 'selected'],
        ]);

        return $result;
    }
}

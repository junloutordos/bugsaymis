<?php

namespace App\Services\Impersonation;

use App\Models\ImpersonationSession;
use Illuminate\Support\Collection;

/** Plain-language rows for the View as page. */
class SessionPresenter
{
    public const OUTCOMES = [
        'exited' => 'Exited',
        'expired' => 'Time limit reached',
        'signed_out' => 'Signed out',
        'account_closed' => 'Account closed',
    ];

    public function presentMany(Collection $sessions): array
    {
        return $sessions->map(fn (ImpersonationSession $s) => $this->present($s))->values()->all();
    }

    public function present(ImpersonationSession $s): array
    {
        $status = $s->status;
        $when = $s->started_at->copy()->timezone(config('app.timezone'));

        return [
            'id' => $s->id,
            'day' => $when->isToday() ? 'Today' : ($when->isYesterday() ? 'Yesterday' : $when->format('F j, Y')),
            'when' => $when->format('M j, Y · g:i A'),
            'time' => $when->format('g:i A'),
            'target' => $s->target_name,
            'kind' => $s->kind,
            'roles' => $s->target_roles ?? [],
            'admin' => $s->admin?->name ?? 'Unknown',
            'reason' => $s->reason,
            'live' => $status === 'live',
            'status' => $status,
            'outcome' => match ($status) {
                'live' => 'Live',
                'timed_out' => 'Timed out',
                default => self::OUTCOMES[$s->end_reason] ?? 'Ended',
            },
            'length' => self::length($s->duration_seconds),
            'actions' => (int) $s->actions_count,
            'rehearsals' => (int) $s->rehearsals_count,
            'blocked' => (int) $s->blocked_count,
            'mail_held' => (int) $s->mail_held_count,
            'ended_at' => $s->ended_at?->copy()->timezone(config('app.timezone'))->format('M j, Y · g:i A'),
            'expires_at' => $s->expires_at->toIso8601String(),
            'ip' => $s->ip_address,
            'device' => \App\Services\AuditLogPresenter::device($s->user_agent),
        ];
    }

    public static function length(int $seconds): string
    {
        if ($seconds < 60) {
            return '<1 min';
        }
        $minutes = intdiv($seconds, 60);

        return $minutes <= 120 ? "{$minutes} min" : intdiv($minutes, 60).' h '.($minutes % 60).' min';
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One "view as" session: who looked as whom, why, for how long, how it ended, and what happened in it.
 * Append-only in spirit — rows are never deleted; the audit rows it groups carry its id.
 */
class ImpersonationSession extends Model
{
    protected $fillable = [
        'admin_id', 'kind', 'target_id', 'target_name', 'target_roles', 'reason', 'started_at', 'expires_at', 'ended_at',
        'end_reason', 'ip_address', 'user_agent', 'actions_count', 'rehearsals_count', 'blocked_count', 'mail_held_count',
    ];

    protected $casts = [
        'target_roles' => 'array',
        'started_at' => 'datetime',
        'expires_at' => 'datetime',
        'ended_at' => 'datetime',
    ];

    public function admin()
    {
        return $this->belongsTo(User::class, 'admin_id');
    }

    /** live | ended | timed_out (never closed — the browser was shut — and past its cap). */
    public function getStatusAttribute(): string
    {
        if ($this->ended_at) {
            return 'ended';
        }

        return now()->greaterThanOrEqualTo($this->expires_at) ? 'timed_out' : 'live';
    }

    public function getDurationSecondsAttribute(): int
    {
        $end = $this->ended_at ?? min(now(), $this->expires_at);

        return max(0, (int) $this->started_at->diffInSeconds($end));
    }
}

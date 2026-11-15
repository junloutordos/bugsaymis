<?php

namespace App\Models\Calendar;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GoogleCalendarConnection extends Model
{
    protected $table = 'google_calendar_connections';

    protected $fillable = [
        'user_id', 'google_email', 'refresh_token', 'access_token', 'expires_at', 'scopes',
        'sync_token', 'last_synced_at', 'last_opened_at', 'status', 'last_error',
    ];

    protected $hidden = ['refresh_token', 'access_token', 'sync_token'];

    protected $casts = [
        'refresh_token' => 'encrypted',
        'access_token' => 'encrypted',
        'expires_at' => 'datetime',
        'last_synced_at' => 'datetime',
        'last_opened_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isConnected(): bool
    {
        return $this->status === 'connected';
    }

    /** api_unavailable is retried on the next sync so it heals once the Calendar API is enabled. */
    public function canSync(): bool
    {
        return in_array($this->status, ['connected', 'api_unavailable'], true);
    }
}

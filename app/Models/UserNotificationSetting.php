<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class UserNotificationSetting extends Model
{
    protected $fillable = [
        'user_id', 'dnd_enabled', 'dnd_until',
        'quiet_enabled', 'quiet_start', 'quiet_end', 'quiet_days',
    ];

    protected $casts = [
        'dnd_enabled'   => 'boolean',
        'dnd_until'     => 'datetime',
        'quiet_enabled' => 'boolean',
        'quiet_days'    => 'array',
    ];
}

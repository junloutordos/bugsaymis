<?php

namespace App\Models\Atlas;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DynaUserSetting extends Model
{
    protected $fillable = ['user_id', 'daily_cap', 'voice_enabled', 'voice_id', 'confirm_mode', 'briefing_enabled', 'briefing_seen_on'];

    protected $casts = ['voice_enabled' => 'boolean', 'daily_cap' => 'integer', 'briefing_enabled' => 'boolean', 'briefing_seen_on' => 'date'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

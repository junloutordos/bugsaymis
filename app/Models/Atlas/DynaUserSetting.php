<?php

namespace App\Models\Atlas;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DynaUserSetting extends Model
{
    protected $fillable = ['user_id', 'daily_cap', 'voice_enabled', 'confirm_mode'];

    protected $casts = ['voice_enabled' => 'boolean', 'daily_cap' => 'integer'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

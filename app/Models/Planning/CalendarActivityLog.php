<?php

namespace App\Models\Planning;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CalendarActivityLog extends Model
{
    protected $table = 'calendar_activity_logs';

    protected $fillable = ['calendar_activity_id', 'actor_id', 'proposal_id', 'action', 'before', 'after', 'reason'];

    protected $casts = ['before' => 'array', 'after' => 'array'];

    public function activity(): BelongsTo
    {
        return $this->belongsTo(CalendarActivity::class, 'calendar_activity_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}

<?php

namespace App\Models\Meetings;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MeetingActionItem extends Model
{
    protected $fillable = ['meeting_id', 'minutes_id', 'task', 'owner_id', 'owner_name', 'due_date', 'done_at', 'source_ms'];

    protected $casts = ['due_date' => 'date', 'done_at' => 'datetime'];

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }
}

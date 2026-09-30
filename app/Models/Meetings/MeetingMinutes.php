<?php

namespace App\Models\Meetings;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MeetingMinutes extends Model
{
    protected $table = 'meeting_minutes';

    protected $fillable = ['meeting_id', 'revision', 'status', 'content', 'generated_by', 'approved_by', 'approved_at'];

    protected $casts = ['content' => 'array', 'approved_at' => 'datetime'];

    public function meeting(): BelongsTo
    {
        return $this->belongsTo(Meeting::class);
    }

    public function actionItems(): HasMany
    {
        return $this->hasMany(MeetingActionItem::class, 'minutes_id');
    }

    public function isApproved(): bool
    {
        return $this->status === 'approved';
    }
}

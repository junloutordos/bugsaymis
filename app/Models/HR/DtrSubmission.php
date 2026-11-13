<?php

namespace App\Models\HR;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DtrSubmission extends Model
{
    protected $table = 'dtr_submissions';

    protected $fillable = [
        'user_id', 'group', 'date_from', 'date_to', 'status', 'submitted_at', 'reviewed_at', 'reviewed_by',
        'locked_at', 'locked_by', 'lock_source', 'lock_reason', 'unlocked_at', 'unlocked_by', 'unlock_reason',
        'late_days', 'totals',
    ];

    protected $casts = [
        'date_from'    => 'date:Y-m-d',
        'date_to'      => 'date:Y-m-d',
        'submitted_at' => 'datetime',
        'reviewed_at'  => 'datetime',
        'locked_at'    => 'datetime',
        'unlocked_at'  => 'datetime',
        'late_days'    => 'integer',
        'totals'       => 'array',
    ];

    protected $attributes = ['status' => 'open'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function lockedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'locked_by');
    }

    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function isLocked(): bool
    {
        return $this->locked_at !== null;
    }
}

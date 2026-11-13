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
        'late_days', 'totals', 'document_id', 'printed_filed_at', 'printed_received_at', 'printed_received_by',
        'printed_attachments_complete', 'printed_receipt_note',
    ];

    protected $casts = [
        'date_from'    => 'date:Y-m-d',
        'date_to'      => 'date:Y-m-d',
        'submitted_at' => 'datetime',
        'reviewed_at'  => 'datetime',
        'locked_at'    => 'datetime',
        'unlocked_at'  => 'datetime',
        'printed_filed_at'    => 'datetime',
        'printed_received_at' => 'datetime',
        'printed_attachments_complete' => 'boolean',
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

    public function document(): BelongsTo
    {
        return $this->belongsTo(\App\Models\Document::class);
    }

    public function isLocked(): bool
    {
        return $this->locked_at !== null;
    }
}

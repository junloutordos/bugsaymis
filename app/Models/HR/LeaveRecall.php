<?php

namespace App\Models\HR;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A formal recall of an employee from approved leave for exigency of service: chief recommends, Campus Director decides. */
class LeaveRecall extends Model
{
    public const STATUS_RECOMMENDED = 'recommended';
    public const STATUS_APPROVED    = 'approved';
    public const STATUS_REJECTED    = 'rejected';
    public const STATUS_WITHDRAWN   = 'withdrawn';

    protected $table = 'leave_recalls';

    protected $fillable = [
        'recall_no', 'leave_application_id', 'dates', 'days', 'exigency', 'status',
        'recommended_by', 'recommended_at', 'decided_by', 'decided_at', 'decision_remarks',
        'credits_restored', 'acknowledged_at', 'memo_path',
    ];

    protected $casts = [
        'dates'            => 'array',
        'days'             => 'decimal:2',
        'credits_restored' => 'decimal:3',
        'recommended_at'   => 'datetime',
        'decided_at'       => 'datetime',
        'acknowledged_at'  => 'datetime',
    ];

    public function leaveApplication(): BelongsTo
    {
        return $this->belongsTo(LeaveApplication::class);
    }

    public function recommendedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recommended_by');
    }

    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}

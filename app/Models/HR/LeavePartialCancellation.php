<?php

namespace App\Models\HR;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Dates dropped from an approved or pending leave application, with the credits that went back. */
class LeavePartialCancellation extends Model
{
    protected $table = 'leave_partial_cancellations';

    protected $fillable = [
        'leave_application_id',
        'dates',
        'days',
        'credits_restored',
        'lwop_days_cancelled',
        'reason',
        'requested_by',
        'requested_at',
        'decided_by',
        'decided_at',
        'decision_remarks',
    ];

    protected $casts = [
        'dates'               => 'array',
        'days'                => 'decimal:2',
        'credits_restored'    => 'decimal:3',
        'lwop_days_cancelled' => 'decimal:3',
        'requested_at'        => 'datetime',
        'decided_at'          => 'datetime',
    ];

    public function leaveApplication(): BelongsTo
    {
        return $this->belongsTo(LeaveApplication::class);
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Ledger: one row per action a delegate took under an approvals delegation. */
class DelegationAction extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'delegation_id', 'delegate_id', 'delegator_id', 'action',
        'subject_type', 'subject_id', 'subject_label', 'stage', 'occurred_at',
    ];

    protected $casts = ['occurred_at' => 'datetime'];

    public function delegate(): BelongsTo { return $this->belongsTo(User::class, 'delegate_id'); }
    public function delegator(): BelongsTo { return $this->belongsTo(User::class, 'delegator_id'); }
    public function delegation(): BelongsTo { return $this->belongsTo(AccessDelegation::class, 'delegation_id'); }
}

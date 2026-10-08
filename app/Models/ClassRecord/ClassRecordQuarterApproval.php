<?php

namespace App\Models\ClassRecord;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ClassRecordQuarterApproval extends Model
{
    public const TYPE_SUBMISSION = 'submission';
    public const TYPE_UNLOCK = 'unlock';

    public const STATUS_AWAITING_AUH = 'awaiting_auh';
    public const STATUS_AWAITING_ACIDAA = 'awaiting_acidaa';
    public const STATUS_AWAITING_CID = 'awaiting_cid';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_RETURNED = 'returned';
    public const STATUS_CANCELLED = 'cancelled';

    public const OPEN_STATUSES = [
        self::STATUS_AWAITING_AUH, self::STATUS_AWAITING_ACIDAA, self::STATUS_AWAITING_CID,
    ];

    protected $table = 'class_record_quarter_approvals';

    protected $guarded = [];

    protected $casts = [
        'quarter' => 'integer',
        'cycle' => 'integer',
        'cascade_quarters' => 'array',
        'requested_at' => 'datetime',
        'auh_at' => 'datetime',
        'acidaa_at' => 'datetime',
        'cid_at' => 'datetime',
        'last_reminded_at' => 'datetime',
        'legacy_record_signoff' => 'boolean',
    ];

    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereIn('status', self::OPEN_STATUSES);
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN_STATUSES, true);
    }

    public function classRecord(): BelongsTo { return $this->belongsTo(ClassRecord::class); }
    public function quarterRow(): BelongsTo { return $this->belongsTo(ClassRecordQuarter::class, 'class_record_quarter_id'); }
    public function requestedBy(): BelongsTo { return $this->belongsTo(User::class, 'requested_by_id'); }
    public function auhUser(): BelongsTo { return $this->belongsTo(User::class, 'auh_user_id'); }
    public function acidaaUser(): BelongsTo { return $this->belongsTo(User::class, 'acidaa_user_id'); }
    public function auhBy(): BelongsTo { return $this->belongsTo(User::class, 'auh_by_id'); }
    public function acidaaBy(): BelongsTo { return $this->belongsTo(User::class, 'acidaa_by_id'); }
    public function cidBy(): BelongsTo { return $this->belongsTo(User::class, 'cid_by_id'); }
}

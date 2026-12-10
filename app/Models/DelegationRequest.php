<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A request to delegate an approver's authority to someone else under a Special Order.
 * Approval by an Administrator creates an AccessDelegation (kind 'approvals').
 */
class DelegationRequest extends Model
{
    public const STATUS_PENDING_ACCEPTANCE = 'pending_acceptance';
    public const STATUS_PENDING_REVIEW     = 'pending_review';
    public const STATUS_APPROVED           = 'approved';
    public const STATUS_RETURNED           = 'returned';
    public const STATUS_REJECTED           = 'rejected';
    public const STATUS_CANCELLED          = 'cancelled';
    public const STATUS_REVOKED            = 'revoked';
    public const STATUS_EXPIRED            = 'expired';

    public const SO_ISSUANCE = 'issuance';
    public const SO_UPLOAD   = 'upload';

    /** Statuses that still reserve the delegator (one open delegation per approver). */
    public const OPEN_STATUSES = [self::STATUS_PENDING_ACCEPTANCE, self::STATUS_PENDING_REVIEW, self::STATUS_APPROVED];

    protected $fillable = [
        'request_no', 'delegator_id', 'delegate_id', 'filed_by', 'starts_on', 'ends_on', 'reason', 'pause_delegator',
        'so_source', 'so_issuance_id', 'so_number', 'so_date', 'so_title',
        'so_file_path', 'so_file_name', 'so_file_mime', 'so_file_size',
        'status', 'delegate_responded_at', 'delegate_response_note',
        'decided_by', 'decided_at', 'decision_note', 'delegation_id',
    ];

    protected $casts = [
        'starts_on'             => 'date:Y-m-d',
        'ends_on'               => 'date:Y-m-d',
        'so_date'               => 'date:Y-m-d',
        'pause_delegator'       => 'boolean',
        'delegate_responded_at' => 'datetime',
        'decided_at'            => 'datetime',
    ];

    public static function nextRequestNo(): string
    {
        $year = now()->year;
        $last = static::where('request_no', 'like', "DOA-{$year}-%")->orderByDesc('id')->value('request_no');
        $n = $last ? ((int) substr($last, -4)) + 1 : 1;

        return sprintf('DOA-%d-%04d', $year, $n);
    }

    public function delegator(): BelongsTo { return $this->belongsTo(User::class, 'delegator_id'); }
    public function delegate(): BelongsTo { return $this->belongsTo(User::class, 'delegate_id'); }
    public function filer(): BelongsTo { return $this->belongsTo(User::class, 'filed_by'); }
    public function decider(): BelongsTo { return $this->belongsTo(User::class, 'decided_by'); }
    public function issuance(): BelongsTo { return $this->belongsTo(Issuance::class, 'so_issuance_id'); }
    public function delegation(): BelongsTo { return $this->belongsTo(AccessDelegation::class, 'delegation_id'); }
    public function events(): HasMany { return $this->hasMany(DelegationRequestEvent::class, 'request_id')->orderBy('id'); }
}

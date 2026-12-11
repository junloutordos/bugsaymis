<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GatePass extends Model
{
    protected $table = 'gatepass';

    /** Statuses at which a pass is finally approved ('OCD Approved' is the pre-QMS 4.10 final status). */
    public const FINAL_STATUSES = ['Approved', 'OCD Approved'];

    /**
     * When the Division Chief's approval became final. From this pass date: 'Approved' passes reach the DTR,
     * a blank actual time in falls back to the applied one, official trips are not deducted and personal
     * time outside counts as undertime. Earlier DTRs are left as they were.
     */
    public const APPROVED_DEDUCTS_FROM = '2026-11-25';

    public const OFFICIAL_TYPES = ['official business', 'official time'];

    public static function deductsFromDtr(?string $status, string $date): bool
    {
        return $status === 'OCD Approved' || ($status === 'Approved' && $date >= self::APPROVED_DEDUCTS_FROM);
    }

    /** The recorded time in, else (from the cut-over) the time in applied for on the pass. Null when neither exists. */
    public static function effectiveTimeIn(object $pass, string $date): ?string
    {
        $actual = trim((string) ($pass->actual_timein ?? ''));
        if ($actual !== '') {
            return $actual;
        }

        $applied = $date >= self::APPROVED_DEDUCTS_FROM ? trim((string) ($pass->gatepass_timein ?? '')) : '';

        return $applied !== '' ? $applied : null;
    }

    protected $fillable = [
        'controlno',
        'badgeNumber',
        'gatepass_type',
        'gatepass_timeout',
        'gatepass_timein',
        'gatepass_date',
        'destination',
        'purpose',
        'date_time_approved',
        'actual_timeout',
        'actual_timein',
        'time_consumed',
        'hr_checked_by',
        'hr_checked_at',
        'return_resolution',
        'return_resolution_reason',
        'return_resolved_by',
        'return_resolved_at',
        'status',
        'unit_head_id',
        'unit_head_acted_at',
        'form_rev',
        'remarks',
        'date_time_declined',
        'cancellation_requested_by',
        'cancellation_requested_at',
        'cancellation_reason',
        'cancellation_status',
        'cancellation_decided_by',
        'cancellation_decided_at',
        'cancellation_decision_remarks',
    ];

    protected $casts = [
        'unit_head_acted_at'        => 'datetime',
        'hr_checked_at'             => 'datetime',
        'return_resolved_at'        => 'datetime',
        'cancellation_requested_at' => 'datetime',
        'cancellation_decided_at'   => 'datetime',
    ];

    /**
     * The requester, matched via badgeNumber (gatepass) → badge_id (users).
     * Both columns are stored inconsistently typed (unsignedInteger vs
     * string), which is why other joins in this module CAST both sides to
     * CHAR — a plain belongsTo binds badgeNumber as a query parameter, which
     * MySQL coerces against the varchar column the same way, so this stays
     * behavior-equivalent for the numeric badge IDs actually stored here.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'badgeNumber', 'badge_id');
    }

    /** The Unit Head who recommends this pass (null when the employee has none). */
    public function unitHead(): BelongsTo
    {
        return $this->belongsTo(User::class, 'unit_head_id');
    }

    /** The HR staff who checked the actual time out/in and filed the copy (QMS 4.10 steps 5-6). */
    public function hrCheckedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'hr_checked_by');
    }

    public function cancellationRequestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancellation_requested_by');
    }

    public function cancellationDecidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancellation_decided_by');
    }
}

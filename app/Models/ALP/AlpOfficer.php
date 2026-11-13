<?php

namespace App\Models\ALP;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AlpOfficer extends Model
{
    protected $table = 'alp_officers';

    protected $fillable = ['alp_program_cycle_id', 'alp_membership_id', 'position', 'is_president', 'sort_order', 'registrar_status', 'registrar_remark', 'academic_standing_snapshot', 'certified_by', 'certified_at', 'certification_remarks'];

    protected $casts = ['academic_standing_snapshot' => 'array', 'certified_at' => 'datetime', 'is_president' => 'boolean'];

    public const REMARKS = [
        'verified_eligible' => 'Verified—Eligible',
        'verified_ineligible' => 'Verified—Ineligible',
        'pending_verification' => 'Pending Verification',
    ];

    /** Officers saved before remarks existed have no remark; their status carries the same decision. */
    private const STATUS_REMARK = [
        'certified' => 'verified_eligible',
        'returned' => 'verified_ineligible',
        'pending' => 'pending_verification',
    ];

    public function remarkLabel(): ?string
    {
        $remark = $this->registrar_remark ?: (self::STATUS_REMARK[$this->registrar_status] ?? null);

        return self::REMARKS[$remark] ?? null;
    }

    public function cycle(): BelongsTo
    {
        return $this->belongsTo(AlpProgramCycle::class, 'alp_program_cycle_id');
    }

    public function membership(): BelongsTo
    {
        return $this->belongsTo(AlpMembership::class, 'alp_membership_id');
    }

    public function certifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'certified_by');
    }
}

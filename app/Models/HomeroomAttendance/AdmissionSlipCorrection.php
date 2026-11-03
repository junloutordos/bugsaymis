<?php

namespace App\Models\HomeroomAttendance;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One Registrar correction (or void) of an issued Class Admission Slip, with the reason and what changed. */
class AdmissionSlipCorrection extends Model
{
    protected $table = 'class_admission_slip_corrections';

    protected $fillable = ['slip_id', 'action', 'user_id', 'reason', 'changes'];

    protected $casts = [
        'slip_id' => 'integer',
        'user_id' => 'integer',
        'changes' => 'array',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}

<?php

namespace App\Models\HR;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LeaveTardinessDeductionLine extends Model
{
    protected $table = 'leave_tardiness_deduction_lines';

    protected $fillable = [
        'deduction_id', 'dtr_record_id', 'work_date', 'late_minutes', 'undertime_minutes',
        'is_excluded', 'exclusion_reason', 'charge_to', 'sl_application_id',
    ];

    protected $casts = [
        'work_date'         => 'date:Y-m-d',
        'late_minutes'      => 'decimal:2',
        'undertime_minutes' => 'decimal:2',
        'is_excluded'       => 'boolean',
    ];

    public function deduction(): BelongsTo
    {
        return $this->belongsTo(LeaveTardinessDeduction::class, 'deduction_id');
    }

    public function dtrRecord(): BelongsTo
    {
        return $this->belongsTo(DtrRecord::class);
    }
}

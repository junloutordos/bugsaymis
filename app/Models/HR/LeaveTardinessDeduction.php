<?php

namespace App\Models\HR;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LeaveTardinessDeduction extends Model
{
    protected $table = 'leave_tardiness_deductions';

    protected $fillable = [
        'user_id', 'year', 'month', 'revision', 'basis',
        'days_late', 'late_minutes', 'undertime_minutes', 'excluded_minutes',
        'chargeable_minutes_vl', 'chargeable_minutes_sl',
        'day_equivalent', 'charged_vl', 'charged_sl', 'lwop_days',
        'monthly_salary', 'salary_source', 'salary_source_ref', 'daily_rate', 'salary_deduction_amount',
        'status', 'posted_by', 'posted_at', 'voided_by', 'voided_at', 'void_reason',
        'vl_transaction_id', 'sl_transaction_id',
    ];

    protected $casts = [
        'year'                    => 'integer',
        'month'                   => 'integer',
        'revision'                => 'integer',
        'late_minutes'            => 'decimal:2',
        'undertime_minutes'       => 'decimal:2',
        'excluded_minutes'        => 'decimal:2',
        'day_equivalent'          => 'decimal:3',
        'charged_vl'              => 'decimal:3',
        'charged_sl'              => 'decimal:3',
        'lwop_days'               => 'decimal:3',
        'monthly_salary'          => 'decimal:2',
        'daily_rate'              => 'decimal:2',
        'salary_deduction_amount' => 'decimal:2',
        'posted_at'               => 'datetime',
        'voided_at'               => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(LeaveTardinessDeductionLine::class, 'deduction_id')->orderBy('work_date');
    }

    public function poster(): BelongsTo
    {
        return $this->belongsTo(User::class, 'posted_by');
    }

    public function vlTransaction(): BelongsTo
    {
        return $this->belongsTo(LeaveCreditTransaction::class, 'vl_transaction_id');
    }

    public function slTransaction(): BelongsTo
    {
        return $this->belongsTo(LeaveCreditTransaction::class, 'sl_transaction_id');
    }
}

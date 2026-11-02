<?php

namespace App\Models\Payroll;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PayrollPeriodLine extends Model
{
    protected $fillable = [
        'period_id', 'user_id', 'serial', 'section', 'name', 'position',
        'basic', 'pera', 'gross', 'total_deductions', 'net', 'first_half', 'second_half',
        'is_manual_add', 'days_override', 'salary_source', 'salary_ref', 'days_employed', 'days_in_month', 'flags_json',
    ];

    protected $casts = [
        'basic' => 'decimal:2', 'pera' => 'decimal:2', 'gross' => 'decimal:2',
        'total_deductions' => 'decimal:2', 'net' => 'decimal:2',
        'first_half' => 'decimal:2', 'second_half' => 'decimal:2',
        'is_manual_add' => 'boolean', 'flags_json' => 'array',
    ];

    public function period(): BelongsTo
    {
        return $this->belongsTo(PayrollPeriod::class, 'period_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function amounts(): HasMany
    {
        return $this->hasMany(PayrollLineAmount::class, 'line_id');
    }
}

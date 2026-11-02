<?php

namespace App\Models\Payroll;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PayrollPeriod extends Model
{
    protected $fillable = [
        'year', 'month', 'payroll_no', 'fund_cluster', 'ors_burs_no', 'jev_no', 'status',
        'attendance_year', 'attendance_month', 'totals_json', 'excluded_user_ids', 'computed_at', 'created_by',
    ];

    protected $casts = [
        'year' => 'integer', 'month' => 'integer',
        'attendance_year' => 'integer', 'attendance_month' => 'integer',
        'totals_json' => 'array', 'excluded_user_ids' => 'array', 'computed_at' => 'datetime',
    ];

    public function lines(): HasMany
    {
        return $this->hasMany(PayrollPeriodLine::class, 'period_id');
    }

    public function isEditable(): bool
    {
        return in_array($this->status, ['draft', 'computed'], true);
    }
}

<?php

namespace App\Models\Payroll;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PayrollPeriod extends Model
{
    protected $fillable = [
        'year', 'month', 'payroll_no', 'fund_cluster', 'ors_burs_no', 'jev_no', 'status', 'source',
        'attendance_year', 'attendance_month', 'totals_json', 'excluded_user_ids', 'computed_at',
        'submitted_at', 'approved_at', 'paid_at', 'closed_at', 'wet_scan_path', 'wet_scan_uploaded_at', 'ors_date', 'jev_date', 'created_by',
    ];

    protected $casts = [
        'year' => 'integer', 'month' => 'integer',
        'attendance_year' => 'integer', 'attendance_month' => 'integer',
        'totals_json' => 'array', 'excluded_user_ids' => 'array', 'computed_at' => 'datetime', 'submitted_at' => 'datetime', 'approved_at' => 'datetime', 'paid_at' => 'datetime', 'closed_at' => 'datetime',
        'wet_scan_uploaded_at' => 'datetime', 'ors_date' => 'date:Y-m-d', 'jev_date' => 'date:Y-m-d',
    ];

    public function lines(): HasMany
    {
        return $this->hasMany(PayrollPeriodLine::class, 'period_id');
    }

    public function signatures(): HasMany
    {
        return $this->hasMany(PayrollPeriodSignature::class, 'period_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(PayrollPeriodEvent::class, 'period_id');
    }

    public function varianceRuns(): HasMany
    {
        return $this->hasMany(PayrollVarianceRun::class, 'period_id');
    }

    public function isImported(): bool
    {
        return $this->source === 'import';
    }

    public function isEditable(): bool
    {
        return in_array($this->status, ['draft', 'computed'], true);
    }
}

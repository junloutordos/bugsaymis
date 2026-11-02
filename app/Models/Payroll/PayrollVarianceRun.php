<?php

namespace App\Models\Payroll;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PayrollVarianceRun extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['period_id', 'filename', 's3_key', 'sheet_name', 'summary', 'details', 'created_by'];

    protected $casts = ['summary' => 'array', 'details' => 'array'];

    public function period(): BelongsTo
    {
        return $this->belongsTo(PayrollPeriod::class, 'period_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}

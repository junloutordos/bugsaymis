<?php

namespace App\Models\Payroll;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PayrollLineAmount extends Model
{
    protected $fillable = ['line_id', 'component_id', 'amount', 'origin', 'auto_value', 'note', 'updated_by'];

    protected $casts = ['amount' => 'decimal:2', 'auto_value' => 'decimal:2'];

    public function line(): BelongsTo
    {
        return $this->belongsTo(PayrollPeriodLine::class, 'line_id');
    }

    public function component(): BelongsTo
    {
        return $this->belongsTo(PayrollComponent::class, 'component_id');
    }
}

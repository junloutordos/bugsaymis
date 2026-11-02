<?php

namespace App\Models\Payroll;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Append-only payment ledger row. */
class PayrollLoanEntry extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['loan_id', 'period_id', 'year', 'month', 'amount', 'balance_after', 'source', 'reason', 'created_by'];

    protected $casts = ['amount' => 'decimal:2', 'balance_after' => 'decimal:2'];

    public function loan(): BelongsTo
    {
        return $this->belongsTo(PayrollLoan::class, 'loan_id');
    }
}

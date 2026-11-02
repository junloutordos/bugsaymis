<?php

namespace App\Models\Payroll;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PayrollLoan extends Model
{
    public const LENDERS = ['GSIS', 'PAGIBIG', 'LANDBANK', 'COOP', 'OTHER'];

    protected $fillable = [
        'user_id', 'component_id', 'lender', 'reference_no', 'principal', 'monthly_amortization', 'term_months',
        'start_period', 'end_period', 'opening_balance', 'balance', 'status', 'notes', 'created_by', 'updated_by',
    ];

    protected $casts = [
        'principal' => 'decimal:2', 'monthly_amortization' => 'decimal:2', 'opening_balance' => 'decimal:2', 'balance' => 'decimal:2',
        'start_period' => 'date:Y-m-d', 'end_period' => 'date:Y-m-d', 'term_months' => 'integer',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function component(): BelongsTo
    {
        return $this->belongsTo(PayrollComponent::class, 'component_id');
    }

    public function entries(): HasMany
    {
        return $this->hasMany(PayrollLoanEntry::class, 'loan_id');
    }

    /** Active, inside its start/end months, and (when the balance is known) not yet paid off. */
    public function isScheduledFor(Carbon $month): bool
    {
        $first = $month->copy()->startOfMonth();

        return $this->status === 'active'
            && $this->start_period->lte($first)
            && ($this->end_period === null || $this->end_period->gte($first))
            && ($this->balance === null || (float) $this->balance > 0);
    }
}

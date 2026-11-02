<?php

namespace App\Models\Payroll;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PayrollSalaryBasis extends Model
{
    protected $table = 'payroll_salary_bases';

    protected $fillable = ['user_id', 'monthly_rate', 'salary_grade', 'salary_step', 'effective_from', 'source', 'note', 'created_by'];

    protected $casts = ['monthly_rate' => 'decimal:2', 'effective_from' => 'date:Y-m-d'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

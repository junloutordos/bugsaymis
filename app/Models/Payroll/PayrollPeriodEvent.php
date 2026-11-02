<?php

namespace App\Models\Payroll;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PayrollPeriodEvent extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['period_id', 'event', 'by_user_id', 'reason', 'meta'];

    protected $casts = ['meta' => 'array'];

    public function by(): BelongsTo
    {
        return $this->belongsTo(User::class, 'by_user_id');
    }
}

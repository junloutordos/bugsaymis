<?php

namespace App\Models\Payroll;

use App\Models\DigitalSignature;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PayrollPeriodSignature extends Model
{
    protected $fillable = [
        'period_id', 'slot_code', 'user_id', 'name_snapshot', 'position_snapshot', 'designation_snapshot',
        'digital_signature_id', 'signed_at', 'voided_at', 'void_reason',
    ];

    protected $casts = ['signed_at' => 'datetime', 'voided_at' => 'datetime'];

    public function period(): BelongsTo
    {
        return $this->belongsTo(PayrollPeriod::class, 'period_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function digitalSignature(): BelongsTo
    {
        return $this->belongsTo(DigitalSignature::class);
    }

    public function isValid(): bool
    {
        return $this->signed_at !== null && $this->voided_at === null;
    }
}

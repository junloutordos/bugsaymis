<?php

namespace App\Models\Payroll;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PayrollSignatorySlot extends Model
{
    public const RESOLVERS = ['position', 'role', 'user'];

    protected $fillable = [
        'code', 'box', 'label', 'designation', 'resolver', 'resolver_value', 'acting_user_id', 'acting_from', 'acting_to', 'sign_order', 'is_active',
    ];

    protected $casts = ['acting_from' => 'date:Y-m-d', 'acting_to' => 'date:Y-m-d', 'is_active' => 'boolean', 'sign_order' => 'integer'];

    public function actingUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'acting_user_id');
    }
}

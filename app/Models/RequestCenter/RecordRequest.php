<?php

namespace App\Models\RequestCenter;

use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Model;

class RecordRequest extends Model
{
    protected $table = 'rc_requests';

    protected $guarded = ['id'];

    protected $hidden = ['token_hash', 'token_nonce'];

    protected $casts = [
        'submitted_at' => 'datetime', 'received_at' => 'datetime', 'ready_at' => 'datetime', 'released_at' => 'datetime',
        'privacy_consent_at' => 'datetime', 'or_date' => 'date:Y-m-d', 'amount_paid' => 'decimal:2', 'batch_year' => 'integer',
    ];

    public function items(): HasMany
    {
        return $this->hasMany(Item::class, 'request_id');
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(Attachment::class, 'request_id');
    }

    public function paymentOrder()
    {
        return $this->hasOne(PaymentOrder::class, 'request_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(Event::class, 'request_id')->orderBy('id');
    }
}

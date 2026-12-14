<?php

namespace App\Models\RequestCenter;

use Illuminate\Database\Eloquent\Model;

class PaymentOrder extends Model
{
    protected $table = 'rc_payment_orders';

    protected $guarded = ['id'];

    protected $casts = ['amount' => 'decimal:2', 'lines' => 'array'];

    public function request()
    {
        return $this->belongsTo(RecordRequest::class, 'request_id');
    }

    public function issuer()
    {
        return $this->belongsTo(\App\Models\User::class, 'issued_by');
    }
}

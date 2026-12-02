<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SignatureEvent extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'user_id', 'digital_signature_id', 'signable_type', 'signable_id', 'document_title',
        'module', 'route_name', 'method', 'ip_address', 'user_agent', 'occurred_at',
    ];

    protected $casts = ['occurred_at' => 'datetime'];

    public function digitalSignature()
    {
        return $this->belongsTo(DigitalSignature::class);
    }
}

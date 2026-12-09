<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class IssuedPdf extends Model
{
    protected $fillable = ['sha256', 'signable_type', 'signable_id', 'signature_count', 'size_bytes', 'issued_by', 'issued_at', 'seal_type', 'seal'];

    protected $casts = ['issued_at' => 'datetime'];
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ErrorOccurrence extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'reference', 'request_id', 'user_id', 'status', 'exception_class', 'message',
        'frames', 'route_name', 'url_path', 'fingerprint', 'created_at',
    ];

    protected $casts = [
        'frames'     => 'array',
        'created_at' => 'datetime',
    ];
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SoftwareRequestEvent extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['software_request_id', 'user_id', 'type', 'body', 'meta'];

    protected $casts = ['meta' => 'array'];

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}

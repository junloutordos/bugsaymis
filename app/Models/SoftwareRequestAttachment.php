<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SoftwareRequestAttachment extends Model
{
    protected $fillable = ['software_request_id', 'kind', 'original_name', 'mime', 'size', 's3_key'];

    public function request(): BelongsTo
    {
        return $this->belongsTo(SoftwareRequest::class, 'software_request_id');
    }
}

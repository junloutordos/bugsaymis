<?php

namespace App\Models\RequestCenter;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Model;

class Attachment extends Model
{
    protected $table = 'rc_attachments';

    protected $guarded = ['id'];

    protected $hidden = ['s3_path'];

    protected $casts = ['verified_at' => 'datetime'];

    public function request(): BelongsTo
    {
        return $this->belongsTo(RecordRequest::class, 'request_id');
    }
}

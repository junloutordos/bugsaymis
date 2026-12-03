<?php

namespace App\Models\ALP;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AlpNoticeFile extends Model
{
    protected $table = 'alp_notice_files';

    protected $fillable = ['alp_notice_id', 'file_id', 'original_name', 'mime', 'size', 'uploaded_by', 'removed_at', 'removed_by'];

    protected $casts = ['removed_at' => 'datetime'];

    public function notice(): BelongsTo
    {
        return $this->belongsTo(AlpNotice::class, 'alp_notice_id');
    }
}

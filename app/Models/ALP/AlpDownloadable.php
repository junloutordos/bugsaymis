<?php

namespace App\Models\ALP;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AlpDownloadable extends Model
{
    protected $table = 'alp_downloadables';

    protected $fillable = ['title', 'description', 'file_name', 'file_id', 'size_bytes', 'uploaded_by', 'removed_at', 'removed_by'];

    protected $hidden = ['file_id'];

    protected $casts = ['removed_at' => 'datetime'];

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}

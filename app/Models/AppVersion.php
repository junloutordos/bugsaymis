<?php

namespace App\Models;

use App\Traits\HasNoticeAcknowledgments;
use Illuminate\Database\Eloquent\Model;

class AppVersion extends Model
{
    use HasNoticeAcknowledgments;

    protected $fillable = ['version', 'date', 'remarks', 'changes', 'highlights', 'is_current', 'is_visible', 'announced_at'];

    protected $casts = [
        'is_current' => 'boolean',
        'is_visible' => 'boolean',
        'date' => 'date:Y-m-d',
        'changes' => 'array',
        'highlights' => 'array',
        'announced_at' => 'datetime',
    ];

    /**
     * Mark this version as current and unset all others.
     */
    public function makeCurrent(): void
    {
        static::query()->update(['is_current' => false]);
        $this->update(['is_current' => true]);
    }
}

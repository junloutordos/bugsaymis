<?php

namespace App\Models\Policy;

use Illuminate\Database\Eloquent\Model;

class PolicyVersion extends Model
{
    protected $fillable = ['document_key', 'version', 'title', 'body', 'requires_reacceptance', 'required_from', 'published_by', 'published_at', 'withdrawn_at', 'withdrawn_by'];

    protected $casts = [
        'version' => 'integer',
        'requires_reacceptance' => 'boolean',
        'required_from' => 'date:Y-m-d',
        'published_at' => 'datetime',
        'withdrawn_at' => 'datetime',
    ];

    /** Versions still in effect. Withdrawn ones are kept only as records. */
    public function scopeLive($query)
    {
        return $query->whereNull('withdrawn_at');
    }
}

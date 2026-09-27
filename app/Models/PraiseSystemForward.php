<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PraiseSystemForward extends Model
{
    protected $fillable = ['nomination_id', 'forwarded_by', 'forwarded_at', 'status', 'decided_by', 'decided_at', 'remarks'];

    protected $casts = ['forwarded_at' => 'datetime', 'decided_at' => 'datetime'];

    public function nomination()
    {
        return $this->belongsTo(PraiseNomination::class, 'nomination_id');
    }

    public function forwardedBy()
    {
        return $this->belongsTo(User::class, 'forwarded_by');
    }

    public function decidedBy()
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}

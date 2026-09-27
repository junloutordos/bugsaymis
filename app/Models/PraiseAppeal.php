<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PraiseAppeal extends Model
{
    protected $fillable = ['nomination_id', 'scope', 'filed_by', 'filed_at', 'reason', 'status', 'decided_by', 'decided_at', 'decision_remarks'];

    protected $casts = ['filed_at' => 'datetime', 'decided_at' => 'datetime'];

    public function nomination()
    {
        return $this->belongsTo(PraiseNomination::class, 'nomination_id');
    }

    public function filedBy()
    {
        return $this->belongsTo(User::class, 'filed_by');
    }

    public function decidedBy()
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}

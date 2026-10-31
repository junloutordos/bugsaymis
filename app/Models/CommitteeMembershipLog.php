<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CommitteeMembershipLog extends Model
{
    protected $fillable = ['committee_id', 'user_id', 'action', 'role', 'from_role', 'performed_by', 'note'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function performer()
    {
        return $this->belongsTo(User::class, 'performed_by');
    }
}

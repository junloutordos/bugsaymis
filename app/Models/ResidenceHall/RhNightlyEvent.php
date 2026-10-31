<?php

namespace App\Models\ResidenceHall;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/** Append-only audit trail for a night's records (ISO audit evidence). */
class RhNightlyEvent extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'rh_nightly_events';

    protected $fillable = ['rh_nightly_review_id', 'rh_nightly_record_id', 'user_id', 'action', 'note', 'ip_address'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}

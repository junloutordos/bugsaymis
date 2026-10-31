<?php

namespace App\Models\ResidenceHall;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/** Append-only audit trail for a clinic referral (Data Privacy Act / ISO evidence). */
class RhClinicReferralEvent extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'rh_clinic_referral_events';

    protected $fillable = [
        'rh_clinic_referral_id', 'user_id', 'action', 'from_status', 'to_status', 'note', 'ip_address',
    ];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}

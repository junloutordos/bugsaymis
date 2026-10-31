<?php

namespace App\Models\ResidenceHall;

use Illuminate\Database\Eloquent\Model;

/** Names offered in the "Referred by" dropdown (dorm staff and volunteers who may not have accounts). */
class RhClinicReferrer extends Model
{
    protected $table = 'rh_clinic_referrers';

    protected $fillable = ['name', 'role_label', 'residence_hall', 'user_id', 'is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }
}

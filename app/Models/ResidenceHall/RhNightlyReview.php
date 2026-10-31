<?php

namespace App\Models\ResidenceHall;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/** SSD Chief's next-morning confirmation of one hall's night (SWR-2026-0016). */
class RhNightlyReview extends Model
{
    public const PENDING   = 'pending';
    public const CONFIRMED = 'confirmed';

    protected $table = 'rh_nightly_reviews';

    protected $fillable = [
        'night_date', 'residence_hall', 'status', 'confirmed_by', 'confirmed_at',
        'review_remarks', 'confirmed_pin_verified', 'notified_at',
    ];

    protected function casts(): array
    {
        return [
            'night_date'             => 'date:Y-m-d',
            'confirmed_at'           => 'datetime',
            'notified_at'            => 'datetime',
            'confirmed_pin_verified' => 'boolean',
        ];
    }

    public function records()
    {
        return $this->hasMany(RhNightlyRecord::class, 'rh_nightly_review_id');
    }

    public function confirmer()
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    public function events()
    {
        return $this->hasMany(RhNightlyEvent::class, 'rh_nightly_review_id')->orderBy('id');
    }

    public function isConfirmed(): bool
    {
        return $this->status === self::CONFIRMED;
    }
}

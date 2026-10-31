<?php

namespace App\Models\ResidenceHall;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class RhClinicReferral extends Model
{
    public const PENDING      = 'pending';
    public const ACKNOWLEDGED = 'acknowledged';
    public const CONCURRED    = 'concurred';

    public const STATUSES = [self::PENDING, self::ACKNOWLEDGED, self::CONCURRED];

    protected $table = 'rh_clinic_referrals';

    protected $fillable = [
        'reference_no', 'batch_uuid',
        'rh_intern_id', 'student_id', 'student_name', 'grade_section', 'residence_hall',
        'referred_at', 'complaints', 'intervention', 'remarks', 'photo_keys',
        'referred_by_user_id', 'referrer_id', 'referred_by_name', 'referred_to_user_id', 'submitted_by',
        'status',
        'acknowledged_by', 'acknowledged_at', 'acknowledgment_remarks', 'acknowledged_pin_verified',
        'concurred_by', 'concurred_at', 'concurrence_remarks', 'concurred_pin_verified',
        'nurse_notified_at', 'reminder_count', 'escalated_at',
    ];

    protected function casts(): array
    {
        return [
            'referred_at'               => 'datetime',
            'acknowledged_at'           => 'datetime',
            'concurred_at'              => 'datetime',
            'nurse_notified_at'         => 'datetime',
            'escalated_at'              => 'datetime',
            'photo_keys'                => 'array',
            'acknowledged_pin_verified' => 'boolean',
            'concurred_pin_verified'    => 'boolean',
        ];
    }

    public function intern()
    {
        return $this->belongsTo(RhIntern::class, 'rh_intern_id');
    }

    public function submitter()
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function referredToUser()
    {
        return $this->belongsTo(User::class, 'referred_to_user_id');
    }

    public function acknowledger()
    {
        return $this->belongsTo(User::class, 'acknowledged_by');
    }

    public function concurrer()
    {
        return $this->belongsTo(User::class, 'concurred_by');
    }

    public function events()
    {
        return $this->hasMany(RhClinicReferralEvent::class, 'rh_clinic_referral_id')->orderBy('id');
    }

    /**
     * Row-level access. Health data: a referral is visible only to
     *  - Administrators,
     *  - view-all holders (Dormitory Manager), limited to their own hall when `rh_hall` is set,
     *  - the person who filed it (view-own),
     *  - the nurse it is addressed to (acknowledge),
     *  - concur holders (SSD Chief), once the nurse has acknowledged it.
     */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        if ($user->isSuperAdmin()) {
            return $query;
        }

        $hall = $user->rh_hall ?: null;
        $any  = false;

        $query->where(function (Builder $w) use ($user, $hall, &$any) {
            if ($user->hasPermission('rh.clinic-referrals.view-all')) {
                $any = true;
                $w->orWhere(fn (Builder $x) => $hall ? $x->where('residence_hall', $hall) : $x->whereRaw('1 = 1'));
            }
            // Filing a referral implies seeing the ones you filed.
            if ($user->hasAnyPermission(['rh.clinic-referrals.view-own', 'rh.clinic-referrals.submit'])) {
                $any = true;
                $w->orWhere('submitted_by', $user->id);
            }
            if ($user->hasPermission('rh.clinic-referrals.acknowledge')) {
                $any = true;
                $w->orWhere('referred_to_user_id', $user->id);
            }
            if ($user->hasPermission('rh.clinic-referrals.concur')) {
                $any = true;
                $w->orWhere(function (Builder $x) use ($hall) {
                    $x->whereIn('status', [self::ACKNOWLEDGED, self::CONCURRED]);
                    if ($hall) {
                        $x->where('residence_hall', $hall);
                    }
                });
            }
        });

        // An empty group adds no constraint, which would expose everything — fail closed.
        if (! $any) {
            $query->whereRaw('1 = 0');
        }

        return $query;
    }

    public function isPending(): bool
    {
        return $this->status === self::PENDING;
    }
}

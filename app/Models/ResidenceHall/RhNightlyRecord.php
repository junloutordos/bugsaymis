<?php

namespace App\Models\ResidenceHall;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/** One submitted form: Headcount, Study Time or Lights Off (SWR-2026-0016). */
class RhNightlyRecord extends Model
{
    public const HEADCOUNT  = 'headcount';
    public const STUDY_TIME = 'study_time';
    public const LIGHTS_OFF = 'lights_off';

    public const TYPES = [self::HEADCOUNT, self::STUDY_TIME, self::LIGHTS_OFF];

    protected $table = 'rh_nightly_records';

    protected $fillable = [
        'rh_nightly_review_id', 'night_date', 'residence_hall', 'form_type', 'submitted_at', 'is_late',
        'remarks', 'photo_keys', 'referrer_id', 'checked_by_user_id', 'checked_by_name', 'submitted_by',
        'present_count', 'absent_count',
    ];

    protected function casts(): array
    {
        return [
            'night_date'   => 'date:Y-m-d',
            'submitted_at' => 'datetime',
            'is_late'      => 'boolean',
            'photo_keys'   => 'array',
        ];
    }

    public function review()
    {
        return $this->belongsTo(RhNightlyReview::class, 'rh_nightly_review_id');
    }

    public function lines()
    {
        return $this->hasMany(RhNightlyHeadcountLine::class, 'rh_nightly_record_id');
    }

    public function submitter()
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }
}

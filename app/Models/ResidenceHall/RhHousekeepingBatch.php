<?php

namespace App\Models\ResidenceHall;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/** One hall's Good Housekeeping Checklist for one day (SWR-2026-0057). */
class RhHousekeepingBatch extends Model
{
    public const DRAFT     = 'draft';
    public const SUBMITTED = 'submitted';
    public const RETURNED  = 'returned';
    public const CONFORMED = 'conformed';

    protected $table = 'rh_housekeeping_batches';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'batch_date'          => 'date:Y-m-d',
            'submitted_at'        => 'datetime',
            'reviewed_at'         => 'datetime',
            'reminded_at'         => 'datetime',
            'is_late'             => 'boolean',
            'submit_pin_verified' => 'boolean',
            'review_pin_verified' => 'boolean',
        ];
    }

    /** Rooms can be scored or corrected only while the Dorm Assistant holds the batch. */
    public function isEditable(): bool
    {
        return in_array($this->status, [self::DRAFT, self::RETURNED], true);
    }

    public function checks()
    {
        return $this->hasMany(RhHousekeepingCheck::class, 'batch_id');
    }

    public function submitter()
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function reviewer()
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}

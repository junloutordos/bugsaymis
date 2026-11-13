<?php

namespace App\Models\HR;

use Illuminate\Database\Eloquent\Model;

class DtrSubmissionSetting extends Model
{
    protected $table = 'dtr_submission_settings';

    protected $fillable = ['group', 'due_days_after_period_end', 'expected_cycle_days', 'auto_lock_working_days', 'required_from'];

    protected $casts = ['required_from' => 'date:Y-m-d'];

    public static function forGroup(string $group): self
    {
        return static::where('group', $group)->firstOrFail();
    }
}

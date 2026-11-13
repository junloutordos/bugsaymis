<?php

namespace App\Models\HR;

use Illuminate\Database\Eloquent\Model;

class DtrSubmissionReminder extends Model
{
    public $timestamps = false;

    protected $table = 'dtr_submission_reminders';

    protected $fillable = ['user_id', 'recipient_id', 'period_end', 'stage', 'sent_at'];

    protected $casts = ['period_end' => 'date:Y-m-d', 'sent_at' => 'datetime'];
}

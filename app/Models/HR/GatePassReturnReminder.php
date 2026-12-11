<?php

namespace App\Models\HR;

use Illuminate\Database\Eloquent\Model;

class GatePassReturnReminder extends Model
{
    protected $table = 'gatepass_return_reminders';

    protected $fillable = ['user_id', 'sent_by', 'kind', 'gatepass_ids', 'sent_on'];

    protected $casts = ['gatepass_ids' => 'array', 'sent_on' => 'date:Y-m-d'];
}

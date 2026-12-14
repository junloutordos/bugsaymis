<?php

namespace App\Models\RequestCenter;

use Illuminate\Database\Eloquent\Model;

class Event extends Model
{
    protected $table = 'rc_events';

    protected $guarded = ['id'];
}

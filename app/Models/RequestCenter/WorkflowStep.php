<?php

namespace App\Models\RequestCenter;

use Illuminate\Database\Eloquent\Model;

class WorkflowStep extends Model
{
    protected $table = 'rc_workflow_steps';

    protected $guarded = ['id'];
}

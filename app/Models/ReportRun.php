<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ReportRun extends Model
{
    protected $fillable = ['user_id', 'report_key', 'filters', 'format', 'row_count'];

    protected $casts = ['filters' => 'array'];
}

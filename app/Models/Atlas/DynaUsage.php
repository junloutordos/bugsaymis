<?php

namespace App\Models\Atlas;

use Illuminate\Database\Eloquent\Model;

class DynaUsage extends Model
{
    protected $table = 'dyna_usage';

    protected $fillable = ['user_id', 'date', 'questions', 'input_tokens', 'output_tokens', 'est_cost_usd'];

    protected $casts = ['date' => 'date'];
}

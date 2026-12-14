<?php

namespace App\Models\RequestCenter;

use Illuminate\Database\Eloquent\Model;

class Window extends Model
{
    protected $table = 'rc_windows';

    protected $guarded = ['id'];

    protected $casts = ['is_active' => 'boolean'];

    public function line()
    {
        return $this->belongsTo(Line::class);
    }
}

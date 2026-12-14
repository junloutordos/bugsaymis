<?php

namespace App\Models\RequestCenter;

use Illuminate\Database\Eloquent\Model;

class Line extends Model
{
    protected $table = 'rc_lines';

    protected $guarded = ['id'];

    protected $casts = ['is_open' => 'boolean', 'is_active' => 'boolean'];

    public function windows()
    {
        return $this->hasMany(Window::class);
    }
}

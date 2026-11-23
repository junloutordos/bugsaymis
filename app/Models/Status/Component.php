<?php

namespace App\Models\Status;

use Illuminate\Database\Eloquent\Model;

class Component extends Model
{
    protected $table = 'status_components';

    protected $fillable = ['slug', 'name', 'group', 'sort_order', 'active'];

    protected $casts = ['active' => 'boolean'];
}

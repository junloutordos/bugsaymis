<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SystemSetting extends Model
{
    protected $primaryKey = 'key';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['key', 'value', 'group', 'updated_by'];

    protected $casts = [
        // json cast keeps false / 0 / [] / strings round-tripping as their own types.
        'value' => 'json',
    ];
}

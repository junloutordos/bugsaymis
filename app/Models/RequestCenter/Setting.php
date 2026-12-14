<?php

namespace App\Models\RequestCenter;

use Illuminate\Database\Eloquent\Model;

class Setting extends Model
{
    protected $table = 'rc_settings';

    protected $guarded = ['id'];

    public static function get(string $key): string
    {
        return (string) static::where('key', $key)->value('value');
    }

    public static function put(string $key, ?string $value): void
    {
        static::updateOrCreate(['key' => $key], ['value' => (string) $value]);
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PraiseCommitteeMember extends Model
{
    protected $fillable = ['user_id', 'level', 'seat', 'is_chairperson', 'is_secretariat', 'active_from', 'active_until'];

    protected $casts = [
        'is_chairperson' => 'boolean',
        'is_secretariat' => 'boolean',
        'active_from' => 'date:Y-m-d',
        'active_until' => 'date:Y-m-d',
    ];

    protected $attributes = ['level' => 'campus'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public static function activeAt(string $level, ?string $date = null)
    {
        $date ??= now()->toDateString();

        return static::where('level', $level)
            ->where('active_from', '<=', $date)
            ->where(function ($q) use ($date) {
                $q->whereNull('active_until')->orWhere('active_until', '>=', $date);
            });
    }
}

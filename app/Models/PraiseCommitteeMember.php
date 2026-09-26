<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PraiseCommitteeMember extends Model
{
    protected $fillable = [
        'user_id', 'level', 'seat', 'award_type_id', 'specialist_role',
        'is_chairperson', 'is_secretariat', 'active_from', 'active_until',
    ];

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

    public function awardType()
    {
        return $this->belongsTo(PraiseAwardType::class, 'award_type_id');
    }

    public static function activeAt(string $level, ?string $date = null)
    {
        $date ??= now()->toDateString();

        return static::where('level', $level)
            ->whereNull('award_type_id')
            ->where('active_from', '<=', $date)
            ->where(function ($q) use ($date) {
                $q->whereNull('active_until')->orWhere('active_until', '>=', $date);
            });
    }

    public static function activeSpecialistsFor(int $awardTypeId, ?string $specialistRole = null, ?string $date = null)
    {
        $date ??= now()->toDateString();

        $query = static::where('award_type_id', $awardTypeId)
            ->where('active_from', '<=', $date)
            ->where(function ($q) use ($date) {
                $q->whereNull('active_until')->orWhere('active_until', '>=', $date);
            });

        if ($specialistRole !== null) {
            $query->where('specialist_role', $specialistRole);
        }

        return $query;
    }
}

<?php

namespace App\Models\Discipline;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DisciplineCaseRemark extends Model
{
    protected $fillable = [
        'discipline_case_id',
        'user_id',
        'type',
        'body',
        'status_from',
        'status_to',
        'visible_to_filer',
    ];

    protected $casts = [
        'visible_to_filer' => 'boolean',
    ];

    public function disciplineCase(): BelongsTo
    {
        return $this->belongsTo(DisciplineCase::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

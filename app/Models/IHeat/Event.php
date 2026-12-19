<?php

namespace App\Models\IHeat;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Timeline entry on an assessment (what the employee sees in the status tracker). */
class Event extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'iheat_events';

    protected $fillable = ['assessment_id', 'actor_id', 'type', 'body', 'meta'];

    protected $casts = ['meta' => 'array', 'created_at' => 'datetime'];

    public function assessment(): BelongsTo
    {
        return $this->belongsTo(Assessment::class);
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One line of a delegation request's human-readable timeline. */
class DelegationRequestEvent extends Model
{
    public $timestamps = false;

    protected $fillable = ['request_id', 'actor_id', 'event', 'note', 'meta', 'created_at'];

    protected $casts = ['meta' => 'array', 'created_at' => 'datetime'];

    public function actor(): BelongsTo { return $this->belongsTo(User::class, 'actor_id'); }
}

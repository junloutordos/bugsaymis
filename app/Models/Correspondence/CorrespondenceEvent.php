<?php

namespace App\Models\Correspondence;

use Illuminate\Database\Eloquent\Model;

/** Append-only audit trail row. Never edited or deleted. */
class CorrespondenceEvent extends Model
{
    protected $table = 'correspondence_events';

    public $timestamps = false;

    protected $fillable = ['correspondence_id', 'recipient_id', 'event', 'actor_id', 'meta', 'ip_address', 'created_at'];

    protected $casts = [
        'meta'       => 'array',
        'created_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::updating(fn () => false);
        static::deleting(fn () => false);
    }
}

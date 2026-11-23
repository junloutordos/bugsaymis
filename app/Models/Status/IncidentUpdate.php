<?php

namespace App\Models\Status;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class IncidentUpdate extends Model
{
    protected $table = 'status_incident_updates';

    public $timestamps = false;

    protected $fillable = ['incident_id', 'status', 'body', 'created_by', 'created_at'];

    protected $casts = ['created_at' => 'datetime'];

    public function incident(): BelongsTo
    {
        return $this->belongsTo(Incident::class, 'incident_id');
    }
}

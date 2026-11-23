<?php

namespace App\Models\Status;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Incident extends Model
{
    protected $table = 'status_incidents';

    protected $fillable = ['title', 'status', 'impact', 'auto', 'started_at', 'resolved_at', 'created_by'];

    protected $casts = ['auto' => 'boolean', 'started_at' => 'datetime', 'resolved_at' => 'datetime'];

    public function updates(): HasMany
    {
        return $this->hasMany(IncidentUpdate::class, 'incident_id')->orderByDesc('created_at')->orderByDesc('id');
    }

    public function components(): BelongsToMany
    {
        return $this->belongsToMany(Component::class, 'status_component_incident', 'incident_id', 'component_id');
    }

    public function isActive(): bool
    {
        return $this->resolved_at === null;
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('resolved_at');
    }
}

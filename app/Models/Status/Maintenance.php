<?php

namespace App\Models\Status;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Maintenance extends Model
{
    protected $table = 'status_maintenances';

    protected $fillable = ['title', 'body', 'starts_at', 'ends_at', 'created_by'];

    protected $casts = ['starts_at' => 'datetime', 'ends_at' => 'datetime'];

    public function components(): BelongsToMany
    {
        return $this->belongsToMany(Component::class, 'status_component_maintenance', 'maintenance_id', 'component_id');
    }

    /** scheduled | in_progress | completed, from the window and the current time. */
    public function state(): string
    {
        if (now()->lt($this->starts_at)) return 'scheduled';
        if (now()->lt($this->ends_at)) return 'in_progress';
        return 'completed';
    }
}

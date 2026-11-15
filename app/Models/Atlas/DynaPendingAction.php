<?php

namespace App\Models\Atlas;

use App\Models\User;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DynaPendingAction extends Model
{
    use HasUuids;

    protected $fillable = ['user_id', 'conversation_id', 'tool', 'input', 'preview', 'risk', 'status', 'confirmed_via', 'result', 'expires_at'];

    protected $casts = ['input' => 'array', 'preview' => 'array', 'result' => 'array', 'expires_at' => 'datetime'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

<?php

namespace App\Models\Digest;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DigestType extends Model
{
    protected $fillable = ['key', 'name', 'cadence', 'blocks', 'audience_roles', 'rollout_mode', 'enabled', 'default_on'];

    protected $casts = [
        'blocks' => 'array',
        'audience_roles' => 'array',
        'enabled' => 'boolean',
        'default_on' => 'boolean',
    ];

    public function editions(): HasMany
    {
        return $this->hasMany(DigestEdition::class);
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(DigestSubscription::class);
    }

    /** The user's own choice when they made one, otherwise the type's default. */
    public function isSubscribed(User $user): bool
    {
        $row = $this->subscriptions()->where('user_id', $user->id)->first();

        return $row ? (bool) $row->enabled : (bool) $this->default_on;
    }
}

<?php

namespace App\Services\Atlas\Dyna;

use App\Models\Division;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;

/**
 * How much of a module's data a person may see through Dyna. One rule for every tool, so Dyna can never show someone
 * more (or less) than their role allows:
 *   all      Administrator, OCD, and (other than chiefs) anyone holding the module's own "manage" permission, e.g. HR
 *   division Division Chiefs and the CID Chief: the people of the division(s) they head or belong to, whatever other permissions they hold
 *   own      everyone else: their own records
 */
class DynaScope
{
    public const ALL = 'all';
    public const DIVISION = 'division';
    public const OWN = 'own';

    /** @param string|list<string>|null $allPermission a module permission (or any of several) that widens scope to everyone */
    public function level(User $user, string|array|null $allPermission = null): string
    {
        if ($user->isSuperAdmin() || $user->hasAnyRole(['Administrator', 'OCD'])) {
            return self::ALL;
        }
        // A chief stays within their division even if their role also holds a module's manage permission.
        if ($user->hasAnyRole(['DivisionChief', 'CID Chief'])) {
            return self::DIVISION;
        }

        return $allPermission && (is_array($allPermission) ? $user->hasAnyPermission($allPermission) : $user->hasPermission($allPermission)) ? self::ALL : self::OWN;
    }

    /** Campus-wide roles (Administrator, OCD) may use a module's data without holding its permission; everyone else needs it. */
    public function allows(User $user, string $permission): bool
    {
        return $this->level($user) === self::ALL || $user->hasPermission($permission);
    }

    /** @return list<int> the divisions a chief heads, plus the one they belong to. */
    public function divisionIds(User $user): array
    {
        return collect(Division::where('division_chief_id', $user->id)->pluck('id')->all())
            ->push($user->division_id)->filter()->unique()->map(fn ($id) => (int) $id)->values()->all();
    }

    /** Narrows a query over users (by their id column) to the people this person may see. */
    public function applyToUsers(EloquentBuilder|Builder $query, User $user, string|array|null $allPermission = null, string $idColumn = 'id', string $divisionColumn = 'division_id'): EloquentBuilder|Builder
    {
        return match ($this->level($user, $allPermission)) {
            self::ALL => $query,
            self::DIVISION => $query->whereIn($divisionColumn, $this->divisionIds($user) ?: [0]),
            default => $query->where($idColumn, $user->id),
        };
    }

    /** Narrows a table owned by a user (an owner column holding users.id) to the rows this person may see. */
    public function applyToOwner(EloquentBuilder|Builder $query, User $user, string $ownerColumn, string|array|null $allPermission = null): EloquentBuilder|Builder
    {
        return match ($this->level($user, $allPermission)) {
            self::ALL => $query,
            self::DIVISION => $query->whereIn($ownerColumn, User::query()->whereIn('division_id', $this->divisionIds($user) ?: [0])->select('id')),
            default => $query->where($ownerColumn, $user->id),
        };
    }

    /** For answers: what the person is looking at. */
    public function label(User $user, string|array|null $allPermission = null): string
    {
        return match ($this->level($user, $allPermission)) {
            self::ALL => 'the whole campus',
            self::DIVISION => Division::whereIn('id', $this->divisionIds($user))->pluck('division_name')->implode(', ') ?: 'your division',
            default => 'your own records',
        };
    }
}

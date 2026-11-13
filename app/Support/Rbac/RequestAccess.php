<?php

namespace App\Support\Rbac;

use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * Single source of truth for "who may do what" on the request modules
 * (Service / Facility / Vehicle / Work requests).
 *
 * Design rules:
 *  - Filing and viewing your OWN requests is self-service: it never depends on
 *    which roles you hold (see config/rbac.php `self_service`).
 *  - Approver / manager roles are ADDITIVE. They add a "view all" scope and
 *    approval stages; they never remove self-service.
 *  - Nobody ever approves their own request. When the requester is themselves
 *    the natural approver of a stage, the stage escalates to the OCD.
 *
 * The Vue pages receive the result of `payload()` as a `can` prop and must not
 * inspect role names themselves.
 */
class RequestAccess
{
    public const MODULE_SERVICE  = 'service';
    public const MODULE_FACILITY = 'facility';
    public const MODULE_VEHICLE  = 'vehicle';
    public const MODULE_WORK     = 'work';

    /** Roles that see every request of a module (besides the requester's own). */
    private const VIEW_ALL_ROLES = [
        self::MODULE_SERVICE  => ['Administrator', 'GSU Head', 'DivisionChief', 'FAD Chief'],
        self::MODULE_FACILITY => ['Administrator', 'GSU Head', 'DivisionChief', 'FAD Chief', 'OCD'],
        self::MODULE_VEHICLE  => ['Administrator', 'GSU Head', 'OCD'],
        self::MODULE_WORK     => ['Administrator', 'GSU Head', 'DivisionChief', 'FAD Chief'],
    ];

    /** Permission that gates the "create" action of each module. */
    private const CREATE_PERMISSION = [
        self::MODULE_SERVICE  => 'facilities.create',
        self::MODULE_FACILITY => 'facilities.create',
        self::MODULE_VEHICLE  => 'vehicles.create',
        self::MODULE_WORK     => 'facilities.create',
    ];

    public static function canFile(User $user, string $module): bool
    {
        return $user->hasPermission(self::CREATE_PERMISSION[$module]);
    }

    public static function isFadApprover(User $user): bool
    {
        return $user->hasAnyRole(['FAD Chief', 'Administrator'])
            || str_contains((string) $user->position, 'FAD');
    }

    public static function canViewAll(User $user, string $module): bool
    {
        return $user->hasAnyRole(self::VIEW_ALL_ROLES[$module])
            || ($module !== self::MODULE_VEHICLE && str_contains((string) $user->position, 'FAD'));
    }

    /** Requester id of a request model (modules disagree on the column name). */
    public static function requesterId(Model $request): ?int
    {
        $id = $request->getAttribute('requestor_id') ?? $request->getAttribute('requester_id');

        return $id === null ? null : (int) $id;
    }

    public static function isRequester(User|int|null $actor, Model $request): bool
    {
        $actorId = $actor instanceof User ? $actor->id : $actor;
        $reqId   = self::requesterId($request);

        return $actorId !== null && $reqId !== null && (int) $actorId === $reqId;
    }

    /**
     * The `can` prop handed to the request module pages.
     *
     * @return array<string,bool>
     */
    public static function payload(User $user, string $module): array
    {
        $viewAll = self::canViewAll($user, $module);

        return [
            'file'             => self::canFile($user, $module),
            'viewAll'          => $viewAll,
            'seeRequester'     => $viewAll,
            'manage'           => $user->hasAnyPermission(['facilities.manage', 'vehicles.manage']),
            'approveDc'        => $user->hasAnyPermission(['facilities.dc-approve', 'vehicles.dc-approve']),
            'approveFad'       => self::isFadApprover($user),
            'approveGsu'       => $user->hasAnyRole(['GSU Head', 'Administrator']),
            'administer'       => $user->isSuperAdmin(),
        ];
    }

    // ─── Escalation ─────────────────────────────────────────────────────────

    /** An active holder of the escalation role (OCD) other than $exclude. */
    public static function escalationApprover(?User $exclude = null): ?User
    {
        $role = Role::where('name', config('rbac.escalation_role', 'OCD'))->first();
        if (! $role) {
            return null;
        }

        return $role->users()
            ->where('users.status', '<>', 'inactive')
            ->when($exclude, fn ($q) => $q->where('users.id', '<>', $exclude->id))
            ->orderBy('users.id')
            ->first();
    }

    /**
     * Division-chief stage approver for a request filed by $requester.
     * If the natural approver IS the requester, the stage escalates to the OCD
     * (a Division Chief reports to the Office of the Campus Director).
     */
    public static function effectiveDivisionChiefId(User $requester, ?int $chiefId): ?int
    {
        if ($chiefId === null || $chiefId !== (int) $requester->id) {
            return $chiefId;
        }

        return self::escalationApprover($requester)?->id;
    }

    /** User-object variant of effectiveDivisionChiefId() for notification routing. */
    public static function escalateIfSelf(User $requester, ?User $chief): ?User
    {
        if (! $chief || (int) $chief->id !== (int) $requester->id) {
            return $chief;
        }

        return self::escalationApprover($requester);
    }

    /**
     * Ids of all division chiefs. A request filed by one of them has its DC
     * stage escalated to the OCD (they cannot approve their own).
     *
     * @return array<int,int>
     */
    public static function chiefRequesterIds(): array
    {
        return \App\Models\Division::whereNotNull('division_chief_id')->pluck('division_chief_id')->map(fn ($i) => (int) $i)->all();
    }

    /**
     * Restrict a request query (relation `requester`) to those awaiting
     * $user's Division-Chief-stage decision: requesters in divisions they
     * chair, plus — for the escalation role — requests filed by other chiefs.
     * Own requests are never included.
     *
     * @param  \Illuminate\Database\Eloquent\Builder  $query
     * @param  iterable<int>  $divisionIds
     */
    public static function scopeAwaitingDivisionChief($query, User $user, iterable $divisionIds, bool $escalateChiefRequests = true)
    {
        $divisionIds = collect($divisionIds)->all();

        return $query->whereHas('requester', function ($q) use ($user, $divisionIds, $escalateChiefRequests) {
            $q->where('users.id', '<>', $user->id)
              ->where(function ($w) use ($user, $divisionIds, $escalateChiefRequests) {
                  $w->whereIn('users.division_id', $divisionIds);
                  if ($escalateChiefRequests && $user->hasRole(config('rbac.escalation_role', 'OCD'))) {
                      $w->orWhereIn('users.id', self::chiefRequesterIds());
                  }
              });
        });
    }

    /**
     * Request for Services only: a request filed by a division chief skips the
     * Division Chief stage entirely and goes straight to FAD (no OCD escalation).
     */
    public static function skipsDivisionChiefStage(User $requester): bool
    {
        return \App\Models\Division::where('division_chief_id', $requester->id)->exists();
    }

    /** True when the DC stage of $requester's request has escalated to OCD. */
    public static function dcStageEscalated(User $requester, ?int $divisionChiefId): bool
    {
        return $divisionChiefId !== null && $divisionChiefId === (int) $requester->id;
    }
}

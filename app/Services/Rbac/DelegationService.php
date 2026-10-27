<?php

namespace App\Services\Rbac;

use App\Models\AccessDelegation;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\NotificationService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Scoped delegations ("Delegate D covers Delegator T's work"), managed from the
 * Access Control hub. Registered as a container singleton: the per-request cache
 * below is flushed on every create/end, and a new app instance (new request, new
 * test) starts empty.
 *
 * Rules:
 *  - Only an Administrator creates or ends a delegation.
 *  - The delegate keeps their own identity — nothing here logs anyone in as the delegator.
 *  - Not transitive: if A covers B and B covers C, A does NOT cover C.
 *  - No duration cap. `ends_on` is optional; an Administrator can end a delegation at any time.
 */
class DelegationService
{
    /** @var array<int, array<string, array<int,int>>> delegate id => module => delegator ids */
    private array $cache = [];

    // ─── Reads (hot path: called from authorization checks) ─────────────────

    /**
     * Ids of the users whose work $delegate currently covers for $module.
     *
     * @return array<int,int>
     */
    public function coveredUserIds(User|int $delegate, string $module): array
    {
        $id = $delegate instanceof User ? (int) $delegate->id : (int) $delegate;

        if (! isset($this->cache[$id])) {
            $map = [];
            AccessDelegation::inForce()
                ->where('delegate_id', $id)
                ->get(['delegator_id', 'modules'])
                ->each(function (AccessDelegation $d) use (&$map) {
                    foreach ((array) $d->modules as $m) {
                        $map[$m][] = (int) $d->delegator_id;
                    }
                });
            $this->cache[$id] = array_map(fn ($ids) => array_values(array_unique($ids)), $map);
        }

        return $this->cache[$id][$module] ?? [];
    }

    public function covers(User|int $delegate, int $delegatorId, string $module): bool
    {
        return in_array($delegatorId, $this->coveredUserIds($delegate, $module), true);
    }

    /** The user plus everyone they currently cover for $module — "whose work may this person act on". */
    public function actingIds(User $user, string $module): array
    {
        return array_values(array_unique(array_merge([(int) $user->id], $this->coveredUserIds($user, $module))));
    }

    /** Who currently covers $delegator for $module (for notices such as "your class record is being handled by …"). */
    public function delegatesOf(int $delegatorId, ?string $module = null): Collection
    {
        return AccessDelegation::inForce()
            ->where('delegator_id', $delegatorId)
            ->with('delegate:id,name')
            ->get()
            ->filter(fn (AccessDelegation $d) => $module === null || in_array($module, (array) $d->modules, true))
            ->pluck('delegate')
            ->filter()
            ->unique('id')
            ->values();
    }

    /**
     * Whose work $actor is doing when they act on something owned by $ownerIds: the first owner
     * they currently cover in $module — or null when they are one of the owners themselves
     * (or cover none of them). Used to mark signatures "for <teacher>".
     *
     * @param  array<int,int|string>  $ownerIds
     */
    public function onBehalfOf(User $actor, array $ownerIds, string $module): ?User
    {
        $ownerIds = array_map('intval', $ownerIds);

        if (in_array((int) $actor->id, $ownerIds, true)) {
            return null;
        }

        $covered = array_values(array_intersect($this->coveredUserIds($actor, $module), $ownerIds));

        return $covered ? User::find($covered[0]) : null;
    }

    /**
     * Extra signature metadata when someone signs on a covered person's behalf. The signer stays the
     * delegate (own PIN, own signature image); this only records who they were covering.
     *
     * @return array<string,mixed>
     */
    public function signatureMeta(?User $onBehalfOf, string $module): array
    {
        return $onBehalfOf
            ? ['on_behalf_of' => $onBehalfOf->id, 'on_behalf_of_name' => $onBehalfOf->name, 'delegation_module' => $module]
            : [];
    }

    public function flush(): void
    {
        $this->cache = [];
    }

    // ─── Writes ─────────────────────────────────────────────────────────────

    /**
     * @param  array<int,string>  $modules
     *
     * @throws ValidationException
     */
    public function create(User $actor, User $delegator, User $delegate, array $modules, ?string $startsOn = null, ?string $endsOn = null, ?string $reason = null): AccessDelegation
    {
        $this->assertAdministrator($actor);

        $modules = collect($modules)->filter(fn ($m) => array_key_exists($m, AccessDelegation::MODULES))->unique()->values();
        $startsOn = $startsOn ?: now()->toDateString();
        $errors = [];

        if ($modules->isEmpty()) {
            $errors['modules'][] = 'Select at least one module to delegate.';
        }
        if ($delegator->is($delegate)) {
            $errors['delegate_id'][] = 'A person cannot cover their own work.';
        }
        if ($delegator->isSuperAdmin()) {
            $errors['delegator_id'][] = 'Administrators cannot be delegated for — they already have full access.';
        }
        if ($delegate->status === 'inactive' || $delegator->status === 'inactive') {
            $errors['delegate_id'][] = 'Both people must be active employees.';
        }
        if ($endsOn !== null && $endsOn < $startsOn) {
            $errors['ends_on'][] = 'The end date cannot be before the start date.';
        }
        if (! $errors && $this->overlapping($delegator, $delegate, $modules->all(), $startsOn, $endsOn)) {
            $errors['delegate_id'][] = 'This person already covers the same modules for that period.';
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        $delegation = DB::transaction(function () use ($actor, $delegator, $delegate, $modules, $startsOn, $endsOn, $reason) {
            $d = AccessDelegation::create([
                'delegator_id' => $delegator->id,
                'delegate_id'  => $delegate->id,
                'modules'      => $modules->all(),
                'starts_on'    => $startsOn,
                'ends_on'      => $endsOn,
                'status'       => AccessDelegation::STATUS_ACTIVE,
                'reason'       => $reason,
                'created_by'   => $actor->id,
            ]);

            AuditLogger::log([
                'user_id'        => $actor->id,
                'action'         => 'rbac.delegation_created',
                'auditable_type' => AccessDelegation::class,
                'auditable_id'   => $d->id,
                'old_values'     => null,
                'new_values'     => $this->auditPayload($d, $delegator, $delegate),
            ]);

            return $d;
        });

        $this->flush();
        $this->notify($delegation, $delegator, $delegate, 'started');

        return $delegation->load(['delegator:id,name', 'delegate:id,name']);
    }

    /**
     * End a delegation immediately. Access disappears on the next request.
     *
     * @throws ValidationException
     */
    public function end(User $actor, AccessDelegation $delegation, ?string $reason = null): AccessDelegation
    {
        $this->assertAdministrator($actor);

        if ($delegation->status !== AccessDelegation::STATUS_ACTIVE) {
            throw ValidationException::withMessages(['delegation' => 'This delegation has already ended.']);
        }

        $delegator = $delegation->delegator()->first();
        $delegate = $delegation->delegate()->first();

        DB::transaction(function () use ($actor, $delegation, $reason, $delegator, $delegate) {
            $before = $this->auditPayload($delegation, $delegator, $delegate);

            $delegation->update([
                'status'     => AccessDelegation::STATUS_ENDED,
                'ended_by'   => $actor->id,
                'ended_at'   => now(),
                'end_reason' => $reason,
            ]);

            AuditLogger::log([
                'user_id'        => $actor->id,
                'action'         => 'rbac.delegation_ended',
                'auditable_type' => AccessDelegation::class,
                'auditable_id'   => $delegation->id,
                'old_values'     => $before,
                'new_values'     => $this->auditPayload($delegation->fresh(), $delegator, $delegate) + ['end_reason' => $reason],
            ]);
        });

        $this->flush();
        if ($delegator && $delegate) {
            $this->notify($delegation, $delegator, $delegate, 'ended');
        }

        return $delegation->fresh(['delegator:id,name', 'delegate:id,name']);
    }

    // ─── Internals ──────────────────────────────────────────────────────────

    private function assertAdministrator(User $actor): void
    {
        if (! $actor->isSuperAdmin()) {
            throw ValidationException::withMessages(['delegation' => 'Only an Administrator can create or end a delegation.']);
        }
    }

    /** An active delegation for the same pair that shares a module and overlaps the requested dates. */
    private function overlapping(User $delegator, User $delegate, array $modules, string $startsOn, ?string $endsOn): bool
    {
        return AccessDelegation::where('status', AccessDelegation::STATUS_ACTIVE)
            ->where('delegator_id', $delegator->id)
            ->where('delegate_id', $delegate->id)
            ->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $startsOn))
            ->when($endsOn !== null, fn ($q) => $q->where('starts_on', '<=', $endsOn))
            ->get(['modules'])
            ->contains(fn (AccessDelegation $d) => array_intersect((array) $d->modules, $modules) !== []);
    }

    private function auditPayload(AccessDelegation $d, ?User $delegator, ?User $delegate): array
    {
        return [
            'target'    => trim(($delegate?->name ?? '?').' covers '.($delegator?->name ?? '?')),
            'delegator' => $delegator?->name,
            'delegate'  => $delegate?->name,
            'modules'   => array_values((array) $d->modules),
            'starts_on' => $d->starts_on?->toDateString(),
            'ends_on'   => $d->ends_on?->toDateString(),
            'status'    => $d->status,
            'reason'    => $d->reason,
        ];
    }

    private function notify(AccessDelegation $d, User $delegator, User $delegate, string $event): void
    {
        $labels = collect((array) $d->modules)->map(fn ($m) => AccessDelegation::MODULES[$m] ?? $m)->implode(', ');
        $window = $d->ends_on ? 'until '.$d->ends_on->format('M j, Y') : 'until ended by an Administrator';

        $started = $event === 'started';
        $url = route('dashboard');

        NotificationService::notifyUser(
            $delegate,
            'Delegation',
            'Covering '.$delegator->name,
            $started ? 'Delegation started' : 'Delegation ended',
            $url,
            $started ? "You now cover {$delegator->name}'s work ({$labels}) {$window}. You act as yourself and sign with your own PIN." : "You no longer cover {$delegator->name}'s work.",
        );

        NotificationService::notifyUser(
            $delegator,
            'Delegation',
            $delegate->name.' covers your work',
            $started ? 'Delegation started' : 'Delegation ended',
            $url,
            $started ? "{$delegate->name} now covers your work ({$labels}) {$window}." : "{$delegate->name} no longer covers your work.",
        );
    }
}

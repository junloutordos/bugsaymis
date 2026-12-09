<?php

namespace Tests\Feature\Delegation\Concerns;

use App\Models\DelegationRequest;
use App\Models\Role;
use App\Models\User;
use App\Services\Delegation\DelegationRequestService;
use App\Services\Delegation\SpecialOrderEvidence;

/** Shared builders for the delegation tests. Evidence is faked: SpecialOrderEvidenceTest covers the real one. */
trait DelegationFixtures
{
    protected function fakeEvidence(): void
    {
        $this->app->bind(SpecialOrderEvidence::class, fn () => new class extends SpecialOrderEvidence {
            public function attach(DelegationRequest $r, array $so): void
            {
                $r->forceFill(['so_source' => $so['source'] ?? 'upload', 'so_number' => $so['number'] ?? 'SO-2026-014'])->save();
            }
        });
    }

    protected function emp(array $attrs = []): User
    {
        return User::factory()->create($attrs + ['account_type' => 'employee', 'status' => 'active']);
    }

    protected function approver(): User
    {
        $u = $this->emp();
        $u->roles()->attach(Role::firstOrCreate(['name' => 'DivisionChief']));

        return $u->fresh();
    }

    protected function admin(): User
    {
        $u = $this->emp();
        $u->roles()->attach(Role::firstOrCreate(['name' => 'Administrator']));

        return $u->fresh();
    }

    protected function filedRequest(?User $delegator = null, ?User $delegate = null, array $over = []): DelegationRequest
    {
        $delegator ??= $this->approver();
        $delegate ??= $this->emp();

        return app(DelegationRequestService::class)->file(
            $delegator, $delegator, $delegate,
            $over['starts'] ?? now()->addDay()->toDateString(), $over['ends'] ?? now()->addDays(10)->toDateString(),
            'On leave', $over['pause'] ?? false, ['source' => 'upload', 'number' => 'SO-2026-014'],
        );
    }

    protected function acceptedRequest(?User $delegator = null, ?User $delegate = null, array $over = []): DelegationRequest
    {
        $r = $this->filedRequest($delegator, $delegate, $over);

        return app(DelegationRequestService::class)->respond($r->delegate, $r, true, null);
    }
}

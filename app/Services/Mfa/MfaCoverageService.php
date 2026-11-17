<?php

namespace App\Services\Mfa;

use App\Models\AuditLog;
use App\Models\Division;
use App\Models\MfaPasskey;
use App\Models\MfaTrustedDevice;
use App\Models\Role;
use App\Models\User;
use App\Services\AuditLogPresenter;
use Illuminate\Database\Eloquent\Builder;

/** Read-only numbers for the Watchtower MFA tab: who has set up two-step sign-in and who hasn't. */
class MfaCoverageService
{
    public function __construct(private MfaPolicy $policy) {}

    private function employees(): Builder
    {
        return User::employees()->where('status', '<>', 'inactive');
    }

    /** @return array<string,mixed> */
    public function summary(bool $withDivisions = true): array
    {
        $people = $this->employees()->get(['id', 'division_id', 'two_factor_confirmed_at', 'mfa_exempt_until']);

        $enrolled = $people->filter(fn ($u) => $u->two_factor_confirmed_at !== null);
        $exempt = $people->filter(fn ($u) => $u->two_factor_confirmed_at === null && $this->policy->isExempt($u));
        $total = $people->count();

        $summary = [
            'employees' => $total,
            'enrolled' => $enrolled->count(),
            'notEnrolled' => $total - $enrolled->count(),
            'exempt' => $exempt->count(),
            'trustedDevices' => MfaTrustedDevice::where('expires_at', '>', now())->count(),
            'passkeysEnabled' => (bool) config('mfa.passkeys.enabled'),
            'withPasskey' => MfaPasskey::whereIn('user_id', $people->pluck('id'))->distinct()->count('user_id'),
            'percent' => $total ? round($enrolled->count() / $total * 100, 1) : 0.0,
            'state' => $this->policy->state(),
            'enforceAt' => $this->policy->enforceAt()?->toIso8601String(),
            'daysUntilEnforcement' => $this->policy->daysUntilEnforcement(),
        ];

        if ($withDivisions) {
            $names = Division::pluck('division_name', 'id');
            $summary['divisions'] = $people->groupBy(fn ($u) => $u->division_id ?? 0)->map(function ($group, $id) use ($names) {
                $en = $group->filter(fn ($u) => $u->two_factor_confirmed_at !== null)->count();
                $ex = $group->filter(fn ($u) => $u->two_factor_confirmed_at === null && $this->policy->isExempt($u))->count();

                return [
                    'id' => $id ?: null,
                    'name' => $id ? ($names[$id] ?? 'Unknown division') : 'No division',
                    'enrolled' => $en,
                    'exempt' => $ex,
                    'not_enrolled' => $group->count() - $en - $ex,
                    'total' => $group->count(),
                ];
            })->sortBy([fn ($a, $b) => ($a['enrolled'] / max(1, $a['total'])) <=> ($b['enrolled'] / max(1, $b['total'])), fn ($a, $b) => $a['name'] <=> $b['name']])->values()->all();
        }

        return $summary;
    }

    /**
     * @param  array{search?:string,division_id?:int|string,role?:string}  $filters
     * @return array<int,array<string,mixed>>
     */
    public function notEnrolled(array $filters = []): array
    {
        $query = $this->employees()->whereNull('two_factor_confirmed_at')->with(['roles:id,name']);

        if (filled($filters['search'] ?? null)) {
            $term = trim($filters['search']);
            $query->where(fn ($w) => $w->where('name', 'like', "%{$term}%")->orWhere('email', 'like', "%{$term}%"));
        }
        if (filled($filters['division_id'] ?? null)) {
            $query->where('division_id', $filters['division_id']);
        }
        if (filled($filters['role'] ?? null)) {
            $query->whereHas('roles', fn ($r) => $r->where('name', $filters['role']));
        }

        $users = $query->orderBy('name')->limit(1000)->get();
        $divisions = Division::pluck('division_name', 'id');
        $lastLogin = AuditLog::where('action', 'login')->where('auditable_type', User::class)
            ->whereIn('auditable_id', $users->pluck('id'))
            ->selectRaw('auditable_id, MAX(created_at) as last_at')->groupBy('auditable_id')->pluck('last_at', 'auditable_id');

        return $users->map(fn (User $u) => [
            'id' => $u->id,
            'name' => $u->name,
            'email' => $u->email,
            'division' => $u->division_id ? ($divisions[$u->division_id] ?? null) : null,
            'role' => $u->roles->first()?->name,
            'last_login_at' => isset($lastLogin[$u->id]) ? \Carbon\Carbon::parse($lastLogin[$u->id])->toIso8601String() : null,
            'last_reminded_at' => $u->mfa_last_reminded_at?->toIso8601String(),
            'status' => $this->policy->isExempt($u) ? 'exempt' : 'not_started',
            'exempt_until' => $this->policy->isExempt($u) ? $u->mfa_exempt_until->toDateString() : null,
            'can_exempt' => $this->policy->canBeExempted($u),
        ])->values()->all();
    }

    /** @return array{divisions:array<int,array{id:int,name:string}>,roles:array<int,string>} */
    public function filterOptions(): array
    {
        return [
            'divisions' => Division::orderBy('division_name')->get(['id', 'division_name'])->map(fn ($d) => ['id' => $d->id, 'name' => $d->division_name])->all(),
            'roles' => Role::orderBy('name')->pluck('name')->all(),
        ];
    }

    /** @return array<int,array{id:int,actor:string,what:string,when_iso:string}> */
    public function recentActivity(int $limit = 15): array
    {
        return AuditLog::where('action', 'like', 'mfa.%')->with('user:id,name')->latest('id')->limit($limit)->get()
            ->map(fn (AuditLog $l) => [
                'id' => $l->id,
                'actor' => $l->user?->name ?? 'The system',
                'what' => AuditLogPresenter::PHRASES[$l->action] ?? AuditLogPresenter::humanise($l->action),
                'when_iso' => $l->created_at->toIso8601String(),
            ])->all();
    }
}

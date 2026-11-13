<?php

namespace App\Services\HR;

use App\Models\Committee;
use App\Models\HR\HazardCommitteeMember;
use App\Models\HR\HazardSetting;
use App\Models\User;
use App\Services\AuditLogger;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * The Hazard Allowance Committee IS a committee in Committee Assignment —
 * this service links to it and reads its live roster; nothing is copied.
 *
 * Roster = committees.head_id (Chair) + the committee_user pivot rows whose
 * term is active today. Pivot role mapping for the report/PDF:
 * co_chair and member → "member", secretary → "secretariat".
 */
class HazardCommitteeService
{
    private ?Collection $roster = null;

    private bool $committeeLoaded = false;

    private ?Committee $committee = null;

    /** The linked committee (even if since revoked — callers surface that). */
    public function committee(): ?Committee
    {
        if (! $this->committeeLoaded) {
            $id = HazardSetting::current()->committee_id;
            $this->committee       = $id ? Committee::with('head:id,name')->find($id) : null;
            $this->committeeLoaded = true;
        }

        return $this->committee;
    }

    public function isLinked(): bool
    {
        return $this->committee() !== null;
    }

    public function isRevoked(): bool
    {
        return $this->committee()?->revoked_at !== null;
    }

    /**
     * Live roster of the linked committee, chair first. Empty when no
     * committee is linked or it has been revoked.
     *
     * @return Collection<int, array{user_id:int,name:string,position:?string,role:string,committee_role:string,term_ends_at:?string}>
     */
    public function roster(): Collection
    {
        if ($this->roster !== null) {
            return $this->roster;
        }

        $committee = $this->committee();
        if (! $committee || $this->isRevoked()) {
            return $this->roster = collect();
        }

        $today = Carbon::today();
        $rows  = [];

        if ($committee->head_id) {
            $head = User::select('id', 'name', 'position', 'status')->find($committee->head_id);
            if ($head && $head->status !== 'inactive') {
                $rows[$head->id] = $this->row($head, 'chair', 'chairperson', null);
            }
        }

        $committee->members()->where('users.status', '<>', 'inactive')->get(['users.id', 'users.name', 'users.position'])
            ->each(function (User $member) use (&$rows, $today) {
                $pivot = $member->pivot;
                $start = $pivot->term_starts_at ? Carbon::parse($pivot->term_starts_at) : null;
                $end   = $pivot->term_ends_at ? Carbon::parse($pivot->term_ends_at) : null;
                if (($start && $start->gt($today)) || ($end && $end->lt($today)) || isset($rows[$member->id])) {
                    return;
                }

                $committeeRole = in_array($pivot->role, ['co_chair', 'secretary'], true) ? $pivot->role : 'member';
                $rows[$member->id] = $this->row(
                    $member,
                    $committeeRole === 'secretary' ? 'secretariat' : 'member',
                    $committeeRole,
                    $end?->toDateString()
                );
            });

        $order = ['chairperson' => 0, 'co_chair' => 1, 'member' => 2, 'secretary' => 3];

        return $this->roster = collect($rows)
            ->sortBy([fn ($a, $b) => $order[$a['committee_role']] <=> $order[$b['committee_role']], fn ($a, $b) => strcmp($a['name'], $b['name'])])
            ->values();
    }

    private function row(User $user, string $role, string $committeeRole, ?string $termEndsAt): array
    {
        return [
            'user_id'        => $user->id,
            'name'           => $user->name,
            'position'       => $user->position,
            'role'           => $role,
            'committee_role' => $committeeRole,
            'term_ends_at'   => $termEndsAt,
        ];
    }

    public function isMember(User $user): bool
    {
        return $this->roster()->contains('user_id', $user->id);
    }

    public function isChair(User $user): bool
    {
        return $this->roster()->contains(fn ($m) => $m['user_id'] === $user->id && in_array($m['committee_role'], ['chairperson', 'co_chair'], true));
    }

    /**
     * What the PDF prints: the live roster, or — until a committee is linked —
     * the rows HR entered by hand before the module existed. The fallback only
     * feeds the signature block; it never grants access.
     *
     * @return Collection<int, array{id:?int,user_id:int,name:string,position:?string,role:string}>
     */
    public function signatories(): Collection
    {
        if ($this->isLinked()) {
            return $this->roster()->map(fn ($m) => [
                'id' => null, 'user_id' => $m['user_id'], 'name' => $m['name'], 'position' => $m['position'], 'role' => $m['role'],
            ])->values();
        }

        return HazardCommitteeMember::with('user:id,name,position')
            ->orderBy('role')->orderBy('sort_order')->get()
            ->filter(fn ($m) => $m->user)
            ->map(fn (HazardCommitteeMember $m) => [
                'id' => $m->id, 'user_id' => $m->user_id, 'name' => $m->user->name, 'position' => $m->user->position, 'role' => $m->role,
            ])->values();
    }

    /** Committees HR can pick from. */
    public function candidates(): Collection
    {
        return Committee::query()->notRevoked()
            ->orderBy('name')
            ->get(['id', 'name', 'so_number', 'issuance_code', 'parent_committee_id'])
            ->map(fn (Committee $c) => [
                'id' => $c->id, 'name' => $c->name, 'so_number' => $c->so_number, 'issuance_code' => $c->issuance_code,
            ]);
    }

    public function link(?int $committeeId, User $by): void
    {
        $setting = HazardSetting::query()->first() ?? new HazardSetting();
        $before  = $setting->committee_id;

        $setting->committee_id = $committeeId;
        $setting->updated_by   = $by->id;
        $setting->save();

        Cache::forget('badge.hazard_member.u'.$by->id);

        AuditLogger::log([
            'action'         => 'hazard_committee_linked',
            'auditable_type' => HazardSetting::class,
            'auditable_id'   => $setting->id,
            'old_values'     => ['committee_id' => $before],
            'new_values'     => ['committee_id' => $committeeId],
        ]);
    }
}

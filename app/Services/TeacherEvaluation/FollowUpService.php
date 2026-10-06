<?php

namespace App\Services\TeacherEvaluation;

use App\Models\TeacherEvaluation\Conference;
use App\Models\TeacherEvaluation\ImprovementPlan;
use App\Models\TeacherEvaluation\Period;
use App\Models\User;
use Illuminate\Support\Collection;

class FollowUpService
{
    public function __construct(private UnitResolver $units) {}

    /** Idempotent: one conference and one plan per teacher per period; an existing row is never reset. */
    public function ensureRows(Period $period, int $teacherId): void
    {
        $teacher = User::find($teacherId);
        if (! $teacher) {
            return;
        }

        $headId = $this->units->unitFor($teacher)?->head_user_id;
        // NULL means the CID Chief acts as AUH (the teacher heads their own unit, or has no unit).
        $auhId = ($headId && (int) $headId !== $teacherId && $this->isActive((int) $headId)) ? (int) $headId : null;
        $keys = ['period_id' => $period->id, 'teacher_id' => $teacherId];

        Conference::firstOrCreate($keys, ['auh_id' => $auhId, 'status' => 'to_schedule']);
        ImprovementPlan::firstOrCreate($keys, ['auh_id' => $auhId, 'status' => 'draft']);
    }

    /** The named AUH; when there is none, or that account is no longer active, any CID Chief. */
    public function actsAsAuh(User $user, ?int $auhId): bool
    {
        if ($auhId !== null && $this->isActive($auhId)) {
            return (int) $auhId === (int) $user->id;
        }

        return $user->hasAnyRole(['CID Chief']);
    }

    public function isChief(User $user): bool
    {
        return $user->hasAnyRole(['CID Chief', 'Administrator']);
    }

    /** @return Collection<int, User> */
    public function chiefs(): Collection
    {
        return $this->activeWithRole('CID Chief');
    }

    /** @return Collection<int, User> who must hear about anything addressed to the AUH */
    public function auhRecipients(?int $auhId): Collection
    {
        return ($auhId && $this->isActive($auhId)) ? User::where('id', $auhId)->get() : $this->chiefs();
    }

    /** @return Collection<int, User> */
    public function hrRecipients(): Collection
    {
        return $this->activeWithRole('HR');
    }

    private function isActive(int $userId): bool
    {
        return User::where('id', $userId)->where('status', 'active')->exists();
    }

    private function activeWithRole(string $role): Collection
    {
        return User::whereHas('roles', fn ($q) => $q->where('name', $role))->where('status', 'active')->get();
    }
}

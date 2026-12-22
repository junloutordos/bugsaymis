<?php

namespace App\Services\IPCRV2\Rating;

use App\Models\EmployeeFunction;
use App\Models\EmployeeFunctionSyncDismissal;
use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\FacultyCommitteeAssignment;
use App\Models\FacultyLoading\LoadAssignment;
use App\Models\User;
use App\Models\WorkDistributionPlan;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Lists what a person would be rated on in a term, without creating anything. The grouping mirrors
 * EmployeeFunctionSyncService::syncForUser(); a row with several tagged plans yields one source per plan.
 */
class RowSourceBuilder
{
    private const CHAIR_ROLES = ['chairperson', 'co_chair'];

    /** @return Collection<int, RowSource> */
    public function forPerson(User $user, AcademicTerm $term): Collection
    {
        $loads = LoadAssignment::with(['subject', 'designation.category'])
            ->where('user_id', $user->id)->where('academic_term_id', $term->id)->orderBy('id')->get();

        $seats = FacultyCommitteeAssignment::with('committee')
            ->where('user_id', $user->id)->where('academic_term_id', $term->id)->orderBy('id')->get();

        // A committee seat mirrored on the load sheet is represented by the seat alone.
        $mirrored = $seats->pluck('load_assignment_id')->filter();
        $loads = $loads->reject(fn ($load) => $load->assignment_type === 'committee' && $mirrored->contains($load->id));

        [$teaching, $others] = $loads->partition(fn ($l) => ! $l->designation_id && $l->assignment_type === 'teaching');
        [$designated, $typed] = $others->partition(fn ($l) => (bool) $l->designation_id);

        $sources = collect();

        // What the IPCR itself would use: a function edited by hand keeps its own wording and plans, and one the
        // person removed is not brought back.
        $synced = EmployeeFunction::with('workDistributionPlans')->where('user_id', $user->id)->where('academic_term_id', $term->id)
            ->whereNotNull('sync_source_key')->orderBy('id')->get()->groupBy('sync_source_key');
        $dismissed = EmployeeFunctionSyncDismissal::where('user_id', $user->id)->pluck('sync_source_key')->flip();
        $add = function (?string $key, string $kind, string $label, Collection $planIds, ?int $designationId = null, ?int $committeeId = null) use ($sources, $synced, $dismissed) {
            $rows = $synced->get($key);
            if (! $rows && $dismissed->has($key)) {
                return;
            }
            if ($rows && ! $rows->contains('source_type', EmployeeFunction::SOURCE_LOAD_ASSIGNMENT)) {
                $label = $rows->first()->label;
                $planIds = $rows->first()->workDistributionPlans->pluck('id')->sort()->values();
            }
            $this->push($sources, $kind, $label, $planIds, $designationId, $committeeId);
        };

        $teachingPlans = $teaching->isEmpty() ? collect() : WorkDistributionPlan::where('load_source', 'teaching')->orderBy('id')->pluck('id');
        foreach ($teaching->groupBy('subject_id') as $group) {
            $add('load_assignment:' . $group->first()->id, RowSource::TEACHING, $group->first()->subject?->name ?? 'Teaching Load', $teachingPlans);
        }

        foreach ($designated->groupBy('designation_id') as $designationId => $group) {
            $first = $group->first();
            $plans = collect($first->designation?->category?->workDistributionPlans()->pluck('work_distribution_plans.id'))
                ->merge($first->designation?->workDistributionPlans()->pluck('work_distribution_plans.id'))
                ->unique()->sort()->values();
            $add('load_assignment:' . $first->id, RowSource::DESIGNATION, $first->description ?? $first->designation?->name ?? 'Designation', $plans, designationId: (int) $designationId);
        }

        foreach ($typed->groupBy('assignment_type') as $type => $group) {
            $add(
                'load_assignment:' . $group->first()->id,
                $type === 'research' ? RowSource::RESEARCH : RowSource::OTHER,
                ucfirst($type) . ' Load',
                WorkDistributionPlan::where('load_source', $type)->orderBy('id')->pluck('id'),
            );
        }

        foreach ($seats->where('status', 'active') as $seat) {
            $add(
                'committee_assignment:' . $seat->id,
                in_array($seat->role, self::CHAIR_ROLES, true) ? RowSource::COMMITTEE_CHAIR : RowSource::COMMITTEE_MEMBER,
                $seat->committee_name,
                $this->seatPlanIds($seat),
                committeeId: $seat->committee_id,
            );
        }

        $personnelPlanIds = DB::table('plan_user')->where('user_id', $user->id)->pluck('work_distribution_plan_id');
        foreach (WorkDistributionPlan::whereIn('id', $personnelPlanIds)->orderBy('id')->get() as $plan) {
            $add('personnel_plan:' . $plan->id, RowSource::PERSONNEL_PLAN, $plan->success_indicator ?? 'Personnel Assignment', collect([$plan->id]));
        }

        // Functions typed in by hand have no source record.
        foreach (EmployeeFunction::where('user_id', $user->id)->where('academic_term_id', $term->id)->whereNull('sync_source_key')->orderBy('id')->get() as $function) {
            $this->push($sources, RowSource::OTHER, $function->label, collect());
        }

        return $sources;
    }

    private function seatPlanIds(FacultyCommitteeAssignment $seat): Collection
    {
        $ids = $seat->workDistributionPlans()->pluck('work_distribution_plans.id');
        if ($ids->isNotEmpty() || ! $seat->committee) {
            return $ids->sort()->values();
        }

        $ids = $seat->committee->workDistributionPlans()->pluck('work_distribution_plans.id');
        if ($ids->isEmpty() && $seat->committee->parent_committee_id) {
            $ids = DB::table('committee_work_distribution_plan')
                ->where('committee_id', $seat->committee->parent_committee_id)
                ->pluck('work_distribution_plan_id');
        }

        return $ids->sort()->values();
    }

    private function push(Collection $sources, string $kind, string $label, Collection $planIds, ?int $designationId = null, ?int $committeeId = null): void
    {
        foreach ($planIds->isEmpty() ? [null] : $planIds as $planId) {
            $sources->push(new RowSource($kind, $label, $designationId, $committeeId, $planId === null ? null : (int) $planId));
        }
    }
}

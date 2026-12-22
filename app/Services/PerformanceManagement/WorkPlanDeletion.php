<?php

namespace App\Services\PerformanceManagement;

use App\Models\User;
use App\Models\WorkDistributionPlan;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;

/**
 * Who may delete work plans, which ones must be kept, and how one is removed. Deleting a performance indicator
 * deletes its plans in the database, so both screens go through here.
 */
class WorkPlanDeletion
{
    /** Tables whose rows would be removed along with a plan: a plan with any of these is part of the record. */
    private const RECORDS = [
        'ipcrs' => 'work_distribution_plan_id',
        'employee_ipcrs_plan' => 'plan_id',
        'faculty_committee_accomplishments' => 'work_distribution_plan_id',
    ];

    /** Narrower than plan editing on purpose: the plan's links, and any records on it, go with it. */
    public function allowedFor(?User $user): bool
    {
        return (bool) $user && ($user->isSuperAdmin() || $user->hasPermission('ipcr.v2.rating-chain.manage'));
    }

    /** @param list<int> $planIds */
    public function hasRecords(array $planIds): bool
    {
        foreach (self::RECORDS as $table => $column) {
            if ($planIds && DB::table($table)->whereIn($column, $planIds)->exists()) {
                return true;
            }
        }

        return false;
    }

    public function delete(WorkDistributionPlan $plan): void
    {
        AuditLogger::log([
            'action' => 'ipcr.work_plan.removed',
            'auditable_type' => WorkDistributionPlan::class,
            'auditable_id' => $plan->id,
            'old_values' => $plan->only(['performance_indicator_id', 'success_indicator', 'fiscal_year', 'rated_by']),
        ]);
        $plan->delete();
    }
}

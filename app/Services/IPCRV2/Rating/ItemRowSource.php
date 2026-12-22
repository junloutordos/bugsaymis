<?php

namespace App\Services\IPCRV2\Rating;

use App\Models\FacultyLoading\FacultyCommitteeAssignment;
use App\Models\FacultyLoading\LoadAssignment;
use Illuminate\Database\Eloquent\Model;

/** What an existing IPCR row is for, read from the employee function it was made from. */
class ItemRowSource
{
    public function for(Model $item): RowSource
    {
        $function = $item->employeeFunction;
        [$type, $id] = array_pad(explode(':', (string) $function?->sync_source_key, 2), 2, null);
        $label = $item->label;

        $planId = $item->work_distribution_plan_id;
        if (! $planId && $item->success_indicator !== null) {
            $planId = $function?->workDistributionPlans->firstWhere('success_indicator', $item->success_indicator)?->id;
        }

        if ($type === 'committee_assignment' && ($seat = FacultyCommitteeAssignment::find($id))) {
            $kind = in_array($seat->role, ['chairperson', 'co_chair'], true) ? RowSource::COMMITTEE_CHAIR : RowSource::COMMITTEE_MEMBER;

            return new RowSource($kind, $label, committeeId: $seat->committee_id, planId: $planId);
        }

        if ($type === 'load_assignment' && ($load = LoadAssignment::find($id))) {
            if ($load->designation_id) {
                return new RowSource(RowSource::DESIGNATION, $label, designationId: $load->designation_id, planId: $planId);
            }
            $kind = match ($load->assignment_type) {
                'teaching' => RowSource::TEACHING,
                'research' => RowSource::RESEARCH,
                default => RowSource::OTHER,
            };

            return new RowSource($kind, $label, planId: $planId);
        }

        return new RowSource($type === 'personnel_plan' ? RowSource::PERSONNEL_PLAN : RowSource::OTHER, $label, planId: $planId);
    }
}

<?php

namespace App\Services\HR;

use App\Models\HR\UnitHead;
use App\Models\User;
use App\Services\PerformanceManagement\IPCRWorkflowService;
use Illuminate\Support\Facades\DB;

/**
 * Who recommends an employee's gate pass (QMS 4.10 step 2). Three parts of the system record a "unit head",
 * so they are tried in order of how deliberately they were set:
 *   1. HR module designation (unit_heads) of the employee's primary organizational unit
 *   2. Data Management office (offices.unit_head) of users.office_id
 *   3. Academic Unit Head (faculty) as used by leave and IPCR
 * No Unit Head (or the employee is their own Unit Head) → null: the Division Chief approves directly.
 */
class GatePassUnitHeadResolver
{
    public function for(User $employee): ?User
    {
        $head = $this->fromHrDesignation($employee)
            ?? $this->fromOffice($employee)
            ?? $this->fromAcademicUnit($employee);

        if (! $head || (int) $head->id === (int) $employee->id) {
            return null;
        }

        return $head;
    }

    private function fromHrDesignation(User $employee): ?User
    {
        $unitId = DB::table('employee_unit_assignments')
            ->where('user_id', $employee->id)
            ->where('is_primary', true)
            ->whereNull('end_date')
            ->whereNull('deleted_at')
            ->value('organizational_unit_id');

        if (! $unitId) {
            return null;
        }

        $userId = UnitHead::current()->where('organizational_unit_id', $unitId)->value('user_id');

        return $this->activeUser($userId);
    }

    private function fromOffice(User $employee): ?User
    {
        if (! $employee->office_id) {
            return null;
        }

        return $this->activeUser(DB::table('offices')->where('id', $employee->office_id)->value('unit_head'));
    }

    private function fromAcademicUnit(User $employee): ?User
    {
        $head = app(IPCRWorkflowService::class)->academicUnitHeadFor($employee);

        return $head && $head->status !== 'inactive' ? $head : null;
    }

    private function activeUser(mixed $id): ?User
    {
        if (! $id) {
            return null;
        }

        return User::where('id', $id)->where('status', '<>', 'inactive')->first();
    }
}

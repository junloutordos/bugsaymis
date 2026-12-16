<?php

namespace App\Http\Controllers\HR;

use App\Http\Controllers\Controller;
use App\Models\HR\LeaveType;
use App\Services\AuditLogger;
use App\Services\HR\LeaveFilingRules;
use Illuminate\Http\Request;
use Inertia\Inertia;

/** HR edits the date-of-filing rules, range picker and day-count setting of each leave type. */
class LeaveFilingRulesController extends Controller
{
    private const FIELDS = ['min_days_notice', 'max_days_after', 'allows_late_filing', 'emergency_declaration', 'allow_date_range', 'counts_calendar_days', 'recallable'];

    public function index(LeaveFilingRules $rules)
    {
        $this->authorize('hr.leave.rules.manage');

        return Inertia::render('HR/Leave/FilingRules', [
            'types' => LeaveType::orderBy('sort_order')->orderBy('id')->get()->map(fn (LeaveType $t) => [
                'id'                   => $t->id,
                'code'                 => $t->code,
                'name'                 => $t->name,
                'is_active'            => (bool) $t->is_active,
                'min_days_notice'      => (int) $t->min_days_notice,
                'max_days_after'       => (int) $t->max_days_after,
                'allows_late_filing'   => (bool) $t->allows_late_filing,
                'emergency_declaration' => $t->emergencyMode(),
                'allow_date_range'     => (bool) $t->allow_date_range,
                'counts_calendar_days' => (bool) $t->counts_calendar_days,
                'recallable'           => (bool) $t->recallable,
                'rule'                 => $rules->describe($t),
            ])->values(),
        ]);
    }

    public function update(Request $request, LeaveType $leaveType)
    {
        $this->authorize('hr.leave.rules.manage');

        $data = $request->validate([
            'min_days_notice'      => 'required|integer|min:0|max:365',
            'max_days_after'       => 'required|integer|min:0|max:365',
            'allows_late_filing'   => 'required|boolean',
            'emergency_declaration' => 'sometimes|required|in:'.implode(',', LeaveType::EMERGENCY_MODES),
            'allow_date_range'     => 'required|boolean',
            'counts_calendar_days' => 'required|boolean',
            'recallable'           => 'sometimes|boolean',
        ]);

        // A setting HR never chose, sent back as shown, stays unset so it keeps following the notice period.
        if ($leaveType->emergency_declaration === null && ($data['emergency_declaration'] ?? null) === $leaveType->emergencyMode()) {
            unset($data['emergency_declaration']);
        }

        $old = $leaveType->only(self::FIELDS);
        $leaveType->update($data);
        $new = $leaveType->fresh()->only(self::FIELDS);

        if ($old != $new) {
            AuditLogger::log([
                'action'         => 'leave.filing_rules.updated',
                'auditable_type' => LeaveType::class,
                'auditable_id'   => $leaveType->id,
                'old_values'     => $old,
                'new_values'     => $new,
            ]);
        }

        return back()->with('success', "{$leaveType->name}: filing rules saved.");
    }
}

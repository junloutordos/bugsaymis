<?php

namespace App\Http\Controllers\HomeroomAttendance;

use App\Http\Controllers\Controller;
use App\Models\HomeroomAttendance\AttendanceSetting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

class SettingsController extends Controller
{
    // ── GET /homeroom-attendance/settings ──────────────────────────────────────

    public function edit()
    {
        return Inertia::render('HomeroomAttendance/Settings/Index', [
            'deductionPoints' => AttendanceSetting::deductionPoints(),
            'defaults'        => AttendanceSetting::DEDUCTION_POINTS_DEFAULT,
            'complianceReminders' => AttendanceSetting::complianceReminders(),
        ]);
    }

    // ── PATCH /homeroom-attendance/settings ────────────────────────────────────

    public function update(Request $request)
    {
        $data = $request->validate([
            'tardy'   => ['required', 'numeric', 'min:0', 'max:1'],
            'cutting' => ['required', 'numeric', 'min:0', 'max:1'],
            'absence' => ['required', 'numeric', 'min:0', 'max:1'],
        ]);

        AttendanceSetting::updateOrCreate(
            ['setting_key' => AttendanceSetting::DEDUCTION_POINTS_KEY],
            ['value' => $data, 'updated_by' => Auth::id()],
        );

        return back()->with('success', 'Deduction points updated.');
    }

    // ── PATCH /homeroom-attendance/settings/compliance-reminders ───────────────

    public function updateComplianceReminders(Request $request)
    {
        $data = $request->validate([
            'enabled'         => ['required', 'boolean'],
            'min_missing'     => ['required', 'integer', 'min:1', 'max:30'],
            'escalation_days' => ['required', 'integer', 'min:2', 'max:30'],
        ]);

        AttendanceSetting::updateOrCreate(
            ['setting_key' => AttendanceSetting::COMPLIANCE_REMINDERS_KEY],
            ['value' => $data, 'updated_by' => Auth::id()],
        );

        return back()->with('success', 'Reminder settings updated.');
    }
}

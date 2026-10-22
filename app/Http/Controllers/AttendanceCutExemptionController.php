<?php

namespace App\Http\Controllers;

use App\Models\HomeroomAttendance\AttendanceCutExemption;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class AttendanceCutExemptionController extends Controller
{
    // ── POST /academic-calendar/exemptions ──────────────────────────────────────

    public function store(Request $request)
    {
        $data = $request->validate([
            'date'        => ['required', 'date'],
            'grade_level' => ['nullable', 'integer', 'between:7,12'],
            'reason'      => ['required', 'string', 'max:255'],
        ]);

        AttendanceCutExemption::create([...$data, 'created_by' => Auth::id()]);

        return back()->with('success', 'Activity day added.');
    }

    // ── DELETE /academic-calendar/exemptions/{exemption} ────────────────────────

    public function destroy(AttendanceCutExemption $exemption)
    {
        $exemption->delete();

        return back()->with('success', 'Activity day removed.');
    }
}

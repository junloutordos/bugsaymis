<?php

namespace App\Http\Controllers;

use App\Models\ICTPMSHistory;
use App\Models\PMS;
use App\Services\PmsAttendanceService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PmsAttendanceController extends Controller
{
    public function __construct(private PmsAttendanceService $attendance) {}

    public function store(Request $request, PMS $pms)
    {
        $data = $request->validate($this->itemRules() + [
            'scheduled_date' => ['required', 'date'],
            'outcome'        => ['required', Rule::in(['done', 'not_attended'])],
            'actual_date'    => ['nullable', 'date', 'before_or_equal:today'],
            'reason'         => ['nullable', 'required_if:outcome,not_attended', Rule::in(PmsAttendanceService::REASONS)],
            'description'    => ['nullable', 'string', 'max:2000'],
            'cost_of_repair' => ['nullable', 'numeric', 'min:0'],
            'remove'         => ['nullable', 'boolean'],
        ]);

        if (! $pms->dates()->whereDate('schedule_date', $data['scheduled_date'])->exists()) {
            throw ValidationException::withMessages(['scheduled_date' => 'That date is not on this schedule.']);
        }
        $this->ensureOnSchedule($pms, $data['equipment_ids']);

        $this->attendance->mark($pms, $data, $request->user());

        return back()->with('success', 'PMS sheet updated.');
    }

    public function destroy(PMS $pms, ICTPMSHistory $mark)
    {
        abort_unless($mark->ict_pms_id === $pms->id && in_array($mark->type, PmsAttendanceService::MARK_TYPES, true), 404);

        $this->attendance->unmark($pms, $mark);

        return back()->with('success', 'Mark removed.');
    }

    public function remove(Request $request, PMS $pms)
    {
        $data = $request->validate($this->itemRules() + [
            'reason' => ['required', Rule::in(PmsAttendanceService::REASONS)],
        ]);
        $this->ensureOnSchedule($pms, $data['equipment_ids']);

        $this->attendance->remove($pms, $data, $request->user());

        return back()->with('success', 'Equipment removed from this schedule.');
    }

    public function restore(Request $request, PMS $pms)
    {
        $data = $request->validate([
            'equipment_ids'   => ['required', 'array', 'min:1'],
            'equipment_ids.*' => ['integer'],
        ]);

        $this->attendance->restore($pms, $data['equipment_ids']);

        return back()->with('success', 'Equipment restored to this schedule.');
    }

    private function itemRules(): array
    {
        return [
            'equipment_ids'    => ['required', 'array', 'min:1'],
            'equipment_ids.*'  => ['integer', 'distinct'],
            'remarks'          => ['nullable', 'required_if:reason,other', 'string', 'max:1000'],
            'inventory_action' => ['nullable', Rule::in([...array_keys(PmsAttendanceService::STATUS_ACTIONS), 'transfer'])],
            'room_id'          => ['nullable', 'required_if:inventory_action,transfer', 'integer', 'exists:rooms,id'],
        ];
    }

    private function ensureOnSchedule(PMS $pms, array $ids): void
    {
        if ($pms->equipments()->whereIn('ict_equipments.id', $ids)->count() !== count($ids)) {
            throw ValidationException::withMessages(['equipment_ids' => 'Some equipment is not on this schedule.']);
        }
    }
}

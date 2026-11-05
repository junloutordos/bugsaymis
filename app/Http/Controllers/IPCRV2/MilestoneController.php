<?php

namespace App\Http\Controllers\IPCRV2;

use App\Http\Controllers\Controller;
use App\Models\IPCRV2\IpcrV2CoreItem;
use App\Models\IPCRV2\IpcrV2Milestone;
use App\Models\IPCRV2\IpcrV2Record;
use App\Models\IPCRV2\IpcrV2SupportItem;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The employee's own milestones (planned, dated deliverables) under one of their IPCR V2 items. Planning is allowed
 * whenever the record is still mutable; due dates must fall inside the rating period.
 */
class MilestoneController extends Controller
{
    public function store(Request $request)
    {
        $data = $request->validate([
            'item_type' => ['required', Rule::in(['core', 'support'])],
            'item_id'   => 'required|integer',
            'title'     => 'required|string|max:200',
            'due_date'  => 'required|date',
            'quantity'  => 'nullable|numeric|min:0|max:100000',
        ]);

        $item = $data['item_type'] === 'core' ? IpcrV2CoreItem::find($data['item_id']) : IpcrV2SupportItem::find($data['item_id']);
        abort_unless($item, 404);
        $record = $this->ownedMutableRecord($request, $item->ipcr_v2_id);
        $this->assertDueDateInPeriod($data['due_date'], $record);

        $col = $data['item_type'] === 'core' ? 'ipcr_v2_core_item_id' : 'ipcr_v2_support_item_id';

        IpcrV2Milestone::create([
            $col         => $item->id,
            'title'      => trim($data['title']),
            'due_date'   => $data['due_date'],
            'quantity'   => $data['quantity'] ?? null,
            'sort_order' => (int) IpcrV2Milestone::where($col, $item->id)->max('sort_order') + 1,
            'created_by' => $request->user()->id,
        ]);

        return back()->with('success', 'Milestone added.');
    }

    public function update(Request $request, IpcrV2Milestone $milestone)
    {
        $record = $this->ownedMutableRecord($request, $milestone->item()?->ipcr_v2_id);

        $data = $request->validate([
            'title'    => 'sometimes|required|string|max:200',
            'due_date' => 'sometimes|required|date',
            'quantity' => 'sometimes|nullable|numeric|min:0|max:100000',
            'status'   => ['sometimes', 'required', Rule::in(IpcrV2Milestone::STATUSES)],
        ]);

        if (isset($data['due_date'])) {
            $this->assertDueDateInPeriod($data['due_date'], $record);
        }
        if (isset($data['title'])) {
            $data['title'] = trim($data['title']);
        }
        if (isset($data['status'])) {
            $data['completed_at'] = $data['status'] === 'done' ? ($milestone->completed_at ?? now()) : null;
        }

        $milestone->update($data);

        return back()->with('success', 'Milestone updated.');
    }

    public function destroy(Request $request, IpcrV2Milestone $milestone)
    {
        $this->ownedMutableRecord($request, $milestone->item()?->ipcr_v2_id);
        $milestone->delete(); // diary entries that pointed at it keep their text; milestone_id is nulled by the FK

        return back()->with('success', 'Milestone removed.');
    }

    private function ownedMutableRecord(Request $request, ?int $recordId): IpcrV2Record
    {
        $record = $recordId ? IpcrV2Record::with('period')->find($recordId) : null;
        abort_unless($record && $record->user_id === $request->user()->id, 403, 'You can only plan milestones on your own IPCR.');
        abort_if($record->isFinalized(), 403, 'This IPCR has been signed by the Director and is final.');
        abort_if($record->isPeriodClosed(), 403, 'The rating period for this IPCR is closed. Records in a closed period are read-only.');

        return $record;
    }

    private function assertDueDateInPeriod(string $date, IpcrV2Record $record): void
    {
        $start = $record->period?->start_date;
        $end   = $record->period?->end_date;
        $d     = Carbon::parse($date);

        if ($start && $end && ($d->lt($start->copy()->startOfDay()) || $d->gt($end->copy()->endOfDay()))) {
            throw ValidationException::withMessages([
                'due_date' => 'Due date must fall within the rating period (' . $start->format('M j, Y') . ' – ' . $end->format('M j, Y') . ').',
            ]);
        }
    }
}

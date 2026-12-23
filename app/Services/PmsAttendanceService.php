<?php

namespace App\Services;

use App\Models\ICTEquipment;
use App\Models\ICTPMSHistory;
use App\Models\PMS;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * What happened to each item on a PMS schedule: done, not attended, or taken off the schedule.
 * A sheet cell is one equipment in one scheduled month, and holds at most one live record.
 */
class PmsAttendanceService
{
    public const DONE = 'PMS';
    public const NOT_ATTENDED = 'Not Attended';
    public const MARK_TYPES = [self::DONE, self::NOT_ATTENDED];

    public const REASONS = ['not_found', 'transferred', 'damaged', 'for_repair', 'disposed', 'in_use', 'other'];

    /** inventory_action => equipment status. 'transfer' moves the room instead. */
    public const STATUS_ACTIONS = [
        'for_repair'   => 'For Repair',
        'for_disposal' => 'For Disposal',
        'disposed'     => 'Disposed',
    ];

    public function mark(PMS $pms, array $data, User $actor): void
    {
        DB::transaction(function () use ($pms, $data, $actor) {
            $scheduled = Carbon::parse($data['scheduled_date']);
            $done = $data['outcome'] === 'done';

            foreach ($data['equipment_ids'] as $id) {
                $this->clearCell($pms, (int) $id, $scheduled);

                ICTPMSHistory::create([
                    'ict_pms_id'     => $pms->id,
                    'equipment_id'   => $id,
                    'scheduled_date' => $scheduled->toDateString(),
                    'pms_date'       => $data['actual_date'] ?? now()->toDateString(),
                    'type'           => $done ? self::DONE : self::NOT_ATTENDED,
                    'reason'         => $done ? null : $data['reason'],
                    'description'    => $data['description'] ?? null,
                    'cost_of_repair' => $data['cost_of_repair'] ?? 0,
                    'remarks'        => $data['remarks'] ?? null,
                    'created_by'     => $actor->id,
                ]);
            }

            $this->applyInventory($data);

            if (! $done && ! empty($data['remove'])) {
                $this->detach($pms, $data['equipment_ids'], $data['reason'], $data['remarks'] ?? null, $actor);
            }

            $this->refreshDateStatuses($pms);
        });
    }

    public function unmark(PMS $pms, ICTPMSHistory $mark): void
    {
        $mark->delete();
        $this->refreshDateStatuses($pms);
    }

    public function remove(PMS $pms, array $data, User $actor): void
    {
        DB::transaction(function () use ($pms, $data, $actor) {
            $this->detach($pms, $data['equipment_ids'], $data['reason'], $data['remarks'] ?? null, $actor);
            $this->applyInventory($data);
            $this->refreshDateStatuses($pms);
        });
    }

    public function restore(PMS $pms, array $equipmentIds): void
    {
        foreach ($equipmentIds as $id) {
            $pms->allEquipments()->updateExistingPivot($id, [
                'removed_at' => null, 'removed_by' => null, 'removal_reason' => null, 'removal_remarks' => null,
            ]);
        }

        $this->refreshDateStatuses($pms);
    }

    /** A scheduled date is done once every item still on the schedule has a record for that month. */
    public function refreshDateStatuses(PMS $pms): void
    {
        $active = $pms->equipments()->pluck('ict_equipments.id');
        $marks = ICTPMSHistory::where('ict_pms_id', $pms->id)
            ->whereIn('type', self::MARK_TYPES)
            ->whereIn('equipment_id', $active)
            ->get(['equipment_id', 'scheduled_date', 'pms_date'])
            ->groupBy(fn ($m) => ($m->scheduled_date ?? $m->pms_date)?->format('Y-m'));

        foreach ($pms->dates()->get() as $date) {
            $marked = ($marks[$date->schedule_date->format('Y-m')] ?? collect())->pluck('equipment_id')->unique();
            $date->forceFill(['status' => $active->isNotEmpty() && $active->diff($marked)->isEmpty() ? 'done' : 'pending'])->save();
        }
    }

    private function clearCell(PMS $pms, int $equipmentId, Carbon $scheduled): void
    {
        ICTPMSHistory::where('ict_pms_id', $pms->id)
            ->where('equipment_id', $equipmentId)
            ->whereIn('type', self::MARK_TYPES)
            ->get()
            ->filter(fn ($m) => ($m->scheduled_date ?? $m->pms_date)?->isSameMonth($scheduled, true))
            ->each->delete();
    }

    private function detach(PMS $pms, array $equipmentIds, string $reason, ?string $remarks, User $actor): void
    {
        foreach ($equipmentIds as $id) {
            $pms->equipments()->updateExistingPivot($id, [
                'removed_at'      => now(),
                'removed_by'      => $actor->id,
                'removal_reason'  => $reason,
                'removal_remarks' => $remarks,
            ]);
        }
    }

    private function applyInventory(array $data): void
    {
        $action = $data['inventory_action'] ?? null;
        if (! $action) {
            return;
        }

        $changes = $action === 'transfer'
            ? ['room_id' => $data['room_id']]
            : ['status' => self::STATUS_ACTIONS[$action]];

        if ($action === 'disposed') {
            $changes['decommissioned_at'] = now()->toDateString();
        }

        ICTEquipment::whereIn('id', $data['equipment_ids'])->get()->each->update($changes);
    }
}

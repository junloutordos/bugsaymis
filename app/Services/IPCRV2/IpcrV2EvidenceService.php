<?php

namespace App\Services\IPCRV2;

use App\Models\Accomplishment;
use App\Models\IPCRV2\IpcrV2Record;

/**
 * The employee's My Accomplishments diary entries linked to the items of one IPCR V2 record, so supervisors, PMT and HR
 * see the evidence behind an item's actual accomplishment. One query for the whole record. Callers are responsible for
 * having authorized the viewer for the record already.
 */
class IpcrV2EvidenceService
{
    /** @return array{core: array<int, array>, support: array<int, array>} item id => entries */
    public function forRecord(IpcrV2Record $record): array
    {
        return $this->forItems($record->coreItems()->pluck('id'), $record->supportItems()->pluck('id'), [$record->user_id]);
    }

    /** Evidence for any set of items, each owner's own entries only. */
    public function forItems($coreIds, $supportIds, array $ownerIds): array
    {
        $entries = Accomplishment::with(['photos', 'milestone:id,title', 'taskUpdate.task.committee:id,name'])
            ->whereIn('user_id', $ownerIds)
            ->where(fn ($q) => $q->whereIn('ipcr_v2_core_item_id', $coreIds)->orWhereIn('ipcr_v2_support_item_id', $supportIds))
            ->orderBy('accomplishment_date')
            ->get();

        $map = fn (Accomplishment $a) => [
            'id'             => $a->id,
            'date'           => $a->accomplishment_date->toDateString(),
            'description'    => $a->description,
            'quantity'       => $a->quantity !== null ? (float) $a->quantity : null,
            'milestone'      => $a->milestone?->title,
            'pulled'         => $a->pulled_at !== null,
            'committee'      => $a->taskUpdate?->task?->committee?->name,
            'proofs'         => $a->photos->map(fn ($p) => ['name' => $p->file_name, 'url' => $p->url])->values()->all(),
        ];

        return [
            'core'    => $entries->whereNotNull('ipcr_v2_core_item_id')->groupBy('ipcr_v2_core_item_id')->map(fn ($g) => $g->map($map)->values()->all())->all(),
            'support' => $entries->whereNotNull('ipcr_v2_support_item_id')->groupBy('ipcr_v2_support_item_id')->map(fn ($g) => $g->map($map)->values()->all())->all(),
        ];
    }
}

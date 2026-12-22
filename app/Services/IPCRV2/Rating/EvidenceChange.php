<?php

namespace App\Services\IPCRV2\Rating;

use App\Models\IPCRV2\IpcrV2CoreItem;
use App\Models\IPCRV2\IpcrV2SupportItem;

/** Diary entries are part of what a row's rater saw, so changing them sends the row back to be rated. */
class EvidenceChange
{
    /** @param iterable<int|null> $coreIds  @param iterable<int|null> $supportIds */
    public static function on(iterable $coreIds, iterable $supportIds): void
    {
        foreach ([IpcrV2CoreItem::class => $coreIds, IpcrV2SupportItem::class => $supportIds] as $model => $ids) {
            $ids = collect($ids)->filter()->unique();
            if ($ids->isNotEmpty()) {
                $model::with('ipcr.period')->whereIn('id', $ids)->get()->each->resetRating();
            }
        }
    }
}

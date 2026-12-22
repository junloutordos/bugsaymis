<?php

namespace App\Services\IPCRV2\Rating;

use App\Models\IPCRV2\IpcrV2Record;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/** What the record pages and the printed IPCR say about row raters. Records on the old rules are left untouched. */
class RowRaterView
{
    public function __construct(private RowScoring $scoring, private RowRatingService $rating) {}

    /** Columns that show as N/A on a row: every column once the whole row is confirmed not applicable. */
    public function offColumns(Model $item): array
    {
        $columns = $this->scoring->columns($item);

        return $item->na_confirmed_at ? $columns : array_values(array_diff($columns, $this->scoring->applicable($item)));
    }

    /**
     * Sets `off_columns` on the record's loaded items, for display only (the items must not be saved afterwards).
     */
    public function mark(IpcrV2Record $record): void
    {
        if (! $record->usesRowRaters()) {
            return;
        }
        $record->loadMissing(['coreItems', 'supportItems']);
        foreach ($record->coreItems->concat($record->supportItems) as $item) {
            $item->setRelation('ipcr', $record->withoutRelations());
            $item->setAttribute('off_columns', $this->offColumns($item));
            $item->unsetRelation('ipcr');
        }
    }

    /** @return list<array<string, mixed>>|null null for a record on the old rules */
    public function for(IpcrV2Record $record, User $viewer): ?array
    {
        if (! $record->usesRowRaters()) {
            return null;
        }
        $this->mark($record);

        $rows = $record->coreItems->map(fn ($i) => ['core', $i])->concat($record->supportItems->map(fn ($i) => ['support', $i]));
        $names = User::whereIn('id', $rows->map(fn ($r) => $r[1]->rater_id)->filter()->unique())->pluck('name', 'id');
        $canConfirm = $record->status === 'Submitted for Rating' && $record->isMutable() && $this->rating->canConfirmNa($viewer, $record);

        $canReassign = $record->status === 'Submitted for Rating' && $record->isMutable() && $this->rating->canReassign($viewer, $record);

        return $rows->map(function ($pair) use ($names, $canConfirm, $canReassign, $record) {
            [$type, $item] = $pair;
            $item->setRelation('ipcr', $record->withoutRelations());
            $state = $this->scoring->state($item);
            $waiting = $this->rating->isWaiting($item);
            $item->unsetRelation('ipcr');

            return [
                'type' => $type,
                'id' => $item->id,
                'label' => $item->label,
                'target' => $item->success_indicator,
                'rater' => $names[$item->rater_id] ?? null,
                'reason' => $item->rater_reason,
                'state' => $state,
                'na_reason' => $item->na_reason,
                'can_confirm' => $canConfirm && $state === 'na_pending',
                'can_reassign' => $canReassign && $waiting,
                'record_id' => $record->id,
                'can_send_back' => $canReassign,
            ];
        })->values()->all();
    }
}

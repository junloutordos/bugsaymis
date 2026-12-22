<?php

namespace App\Models\IPCRV2\Concerns;

/**
 * A score belongs to what the rater saw. When the employee's accomplishment, link or self-rating changes on a
 * row-rater record (only possible after it was returned), the row has to be rated again. The rater is kept.
 */
trait ResetsRatingWhenEntriesChange
{
    public static function bootResetsRatingWhenEntriesChange(): void
    {
        static::updating(function ($item) {
            $entryChanged = collect(array_keys($item->getDirty()))->contains(
                fn ($field) => in_array($field, ['actual_accomplishment', 'mov_link'], true)
                    || (str_starts_with($field, 'self_') && str_ends_with($field, '_rating'))
            );
            $rated = $item->rated_at !== null || $item->na_requested_by !== null;
            if (! $entryChanged || ! $rated || ! $item->ipcr?->usesRowRaters()) {
                return;
            }

            $cleared = [
                'row_average', 'rated_by_id', 'rated_at', 'na_columns', 'na_columns_by_id',
                'na_reason', 'na_requested_by', 'na_confirmed_by', 'na_confirmed_at',
            ];
            foreach ($item->getFillable() as $field) {
                if (str_ends_with($field, '_rating') && ! str_starts_with($field, 'self_')) {
                    $cleared[] = $field;
                }
            }
            if (in_array('chair_rated_at', $item->getFillable(), true)) {
                array_push($cleared, 'chair_rated_by', 'chair_rated_at');
            }
            foreach ($cleared as $field) {
                $item->setAttribute($field, null);
            }
        });
    }
}

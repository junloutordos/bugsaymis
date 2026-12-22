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
            if ($entryChanged && $item->rowCanBeReset()) {
                $item->clearRating();
            }
        });
    }

    /** For changes made outside the row itself, such as its diary evidence. */
    public function resetRating(): void
    {
        // Never a record that has been submitted, signed or closed: nothing there may be wiped.
        if ($this->rowCanBeReset() && ! $this->ipcr->entriesLocked() && $this->ipcr->isMutable()) {
            $this->clearRating();
            $this->save();
        }
    }

    public function rowCanBeReset(): bool
    {
        $scored = $this->rated_at !== null || $this->na_requested_by !== null || ($this->getAttributes()['chair_rated_at'] ?? null) !== null;

        return $scored && $this->ipcr && app(\App\Services\IPCRV2\Rating\RaterAssignment::class)->appliesTo($this->ipcr);
    }

    /** A score that disappears is logged with what it was. */
    public function auditClearedScores(): void
    {
        $had = collect($this->getAttributes())
            ->filter(fn ($value, $field) => $value !== null && ($field === 'row_average' || (str_ends_with($field, '_rating') && ! str_starts_with($field, 'self_'))));
        if ($had->isNotEmpty()) {
            \App\Services\AuditLogger::log([
                'action' => 'ipcr.row.rating_cleared',
                'auditable_type' => static::class,
                'auditable_id' => $this->getKey(),
                'old_values' => $had->all(),
            ]);
        }
    }

    public function clearRating(): void
    {
        $this->auditClearedScores();

        $cleared = [
            'row_average', 'rated_by_id', 'rated_at', 'na_columns', 'na_columns_by_id',
            'na_reason', 'na_requested_by', 'na_confirmed_by', 'na_confirmed_at',
        ];
        foreach ($this->getFillable() as $field) {
            if (str_ends_with($field, '_rating') && ! str_starts_with($field, 'self_')) {
                $cleared[] = $field;
            }
        }
        if (in_array('chair_rated_at', $this->getFillable(), true)) {
            array_push($cleared, 'chair_rated_by', 'chair_rated_at');
        }
        foreach ($cleared as $field) {
            $this->setAttribute($field, null);
        }
    }
}

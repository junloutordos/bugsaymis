<?php

namespace App\Services\IPCRV2\Rating;

use App\Models\FacultyLoading\AcademicTerm;
use App\Models\IPCRV2\IpcrV2Record;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/** Fixes who rates each row when an IPCR is submitted for rating. */
class RaterAssignment
{
    public function __construct(
        private RowRatingSettings $settings,
        private ItemRowSource $sources,
        private RowScoring $scoring,
    ) {}

    /** Whether this record's rows follow the row-rater rules now, or will once it is submitted. */
    public function appliesTo(IpcrV2Record $record): bool
    {
        // An IPCR already submitted under the old method keeps it, also when it comes back and is resubmitted.
        return $record->usesRowRaters() || ($this->settings->enabled() && $record->submitted_for_rating_at === null);
    }

    /** @return Collection<int, \Illuminate\Database\Eloquent\Model> */
    public function items(IpcrV2Record $record): Collection
    {
        return collect($record->coreItems()->with('employeeFunction.workDistributionPlans')->get())
            ->concat($record->supportItems()->with('employeeFunction.workDistributionPlans')->get());
    }

    /** An assigned rater's score is the only one that counts, so scores entered by anyone else are removed. */
    private function dropOtherScores(Model $item): void
    {
        $by = $item->rated_by_id ?? $item->getAttributes()['chair_rated_by'] ?? null;
        if ($by !== null && $by === $item->rater_id) {
            $item->rated_by_id = $by;
            $item->rated_at ??= $item->getAttributes()['chair_rated_at'] ?? now();
            // Entered before the work plan's not-applicable columns were fixed, so drop those and average again.
            foreach (array_diff($this->scoring->columns($item), $this->scoring->applicable($item)) as $column) {
                $item->{"{$column}_rating"} = null;
            }
            $item->row_average = $this->scoring->average($item);

            return;
        }

        $item->auditClearedScores();

        foreach ($this->scoring->columns($item) as $column) {
            $item->{"{$column}_rating"} = null;
        }
        $item->row_average = null;
    }

    /** A row that already has a rater keeps them, so a later rule change never moves it. */
    public function assign(IpcrV2Record $record): void
    {
        if (! $this->appliesTo($record)) {
            return;
        }

        $record->update(['rating_rules_version' => 2]);
        $resolver = app(RaterResolver::class);
        $currentTerm = AcademicTerm::where('is_current', true)->first();

        foreach ($this->items($record) as $item) {
            $item->setRelation('ipcr', $record);
            if ($item->plan_na_columns === null) {
                $item->plan_na_columns = $this->scoring->planOff($item);
            }
            $item->self_row_average = $this->scoring->average($item, 'self_');
            $term = AcademicTerm::find($item->employeeFunction?->academic_term_id) ?? $currentTerm;
            if ($item->rater_id === null) {
                if ($term) {
                    $result = $resolver->resolve($record->user, $this->sources->for($item), $term);
                    $item->rater_id = $result->rater?->id;
                    $item->rater_reason = $result->reason;
                }
                $this->dropOtherScores($item);
            }
            $item->save();
        }
    }
}

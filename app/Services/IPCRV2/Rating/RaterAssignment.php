<?php

namespace App\Services\IPCRV2\Rating;

use App\Models\FacultyLoading\AcademicTerm;
use App\Models\IPCRV2\IpcrV2Record;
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
        return $record->usesRowRaters() || $this->settings->enabled();
    }

    /** @return Collection<int, \Illuminate\Database\Eloquent\Model> */
    public function items(IpcrV2Record $record): Collection
    {
        return collect($record->coreItems()->with('employeeFunction.workDistributionPlans')->get())
            ->concat($record->supportItems()->with('employeeFunction.workDistributionPlans')->get());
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
            $term = AcademicTerm::find($item->employeeFunction?->academic_term_id) ?? $currentTerm;
            if ($item->rater_id === null && $term) {
                $result = $resolver->resolve($record->user, $this->sources->for($item), $term);
                $item->rater_id = $result->rater?->id;
                $item->rater_reason = $result->reason;
            }
            $item->save();
        }
    }
}

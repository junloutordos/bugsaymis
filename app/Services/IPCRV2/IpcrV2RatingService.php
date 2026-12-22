<?php

namespace App\Services\IPCRV2;

use App\Models\IPCRRatingPeriod;
use App\Models\IPCRV2\IpcrV2Record;
use App\Models\IPCRWeightDistribution;

class IpcrV2RatingService
{
    private const DEFAULT_WEIGHTS = ['strategic' => 30, 'core' => 50, 'support' => 20];

    public function __construct(
        private StrategicFunctionService $strategic = new StrategicFunctionService()
    ) {}

    public function computeFinalRating(IpcrV2Record $record): ?float
    {
        $record->loadMissing(['coreItems', 'supportItems', 'user', 'period']);

        $weights = $this->weightsFor($record->user?->division_id);

        $strategicRating = $this->currentOpcrRating($record->period);
        $coreRating = $this->weightedCoreAverage($record->coreItems);
        $supportRating = $this->weightedSupportAverage($record->supportItems);

        if ($record->usesRowRaters()) {
            return $this->sharedAmongRatedParts($weights, $strategicRating, $coreRating, $supportRating);
        }

        if ($strategicRating === null && $coreRating === null && $supportRating === null) {
            return null;
        }

        $total = 0;
        $total += ($weights['strategic'] / 100) * ($strategicRating ?? 0);
        $total += ($weights['core'] / 100) * ($coreRating ?? 0);
        $total += ($weights['support'] / 100) * ($supportRating ?? 0);

        return round($total, 2);
    }

    /** A part with nothing to rate is left out and its weight shared by the others; it never counts as zero. */
    private function sharedAmongRatedParts(array $weights, ?float $strategic, ?float $core, ?float $support): ?float
    {
        // The employee's own work has to be rated, and a weighted OPCR part that is missing is missing data, not N/A.
        if (($core === null && $support === null) || ($strategic === null && $weights['strategic'] > 0)) {
            return null;
        }

        $total = 0.0;
        $used = 0;
        foreach (['strategic' => $strategic, 'core' => $core, 'support' => $support] as $part => $rating) {
            if ($rating !== null) {
                $total += $rating * $weights[$part];
                $used += $weights[$part];
            }
        }

        return $used > 0 ? round($total / $used, 2) : null;
    }

    public function whyNoRating(IpcrV2Record $record): string
    {
        if ($this->weightsFor($record->user?->division_id)['strategic'] > 0 && $this->currentOpcrRating($record->period) === null) {
            return 'The OPCR rating for this period has not been entered yet, so the final rating cannot be computed.';
        }

        return 'This IPCR has no rated rows, so there is no final rating to sign.';
    }

    public function adjectivalRating(?float $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return match (true) {
            $value >= 4.51 => 'Outstanding',
            $value >= 3.51 => 'Very Satisfactory',
            $value >= 2.51 => 'Satisfactory',
            $value >= 1.51 => 'Unsatisfactory',
            default => 'Poor',
        };
    }

    public function currentOpcrRating(?IPCRRatingPeriod $period = null): ?float
    {
        $indicators = $this->strategic->currentIndicators($period);
        $ratings = $indicators->pluck('rating_average')->filter(fn ($v) => $v !== null);

        return $ratings->isEmpty() ? null : round((float) $ratings->avg(), 2);
    }

    private function weightsFor(?int $divisionId): array
    {
        if (! $divisionId) {
            return self::DEFAULT_WEIGHTS;
        }

        $row = IPCRWeightDistribution::where('division_id', $divisionId)->first();

        return $row
            ? ['strategic' => (int) $row->strategic, 'core' => (int) $row->core, 'support' => (int) $row->support]
            : self::DEFAULT_WEIGHTS;
    }

    private function weightedCoreAverage($coreItems): ?float
    {
        $rated = $coreItems->filter(fn ($i) => $i->row_average !== null);
        if ($rated->isEmpty()) {
            return null;
        }

        $totalWeight = (float) $rated->sum('weight_percent');
        if ($totalWeight <= 0) {
            return $this->simpleAverage($rated->pluck('row_average'));
        }

        $weightedSum = $rated->sum(fn ($i) => (float) $i->row_average * (float) $i->weight_percent);

        return round($weightedSum / $totalWeight, 2);
    }

    /**
     * Weighted by each item's snapshotted weight when every rated item has one; otherwise the plain average, which is
     * what records created before Support weights existed keep using.
     */
    private function weightedSupportAverage($supportItems): ?float
    {
        $rated = $supportItems->filter(fn ($i) => $i->row_average !== null);
        if ($rated->isEmpty()) {
            return null;
        }

        if ($rated->contains(fn ($i) => $i->weight_percent === null) || (float) $rated->sum('weight_percent') <= 0) {
            return $this->simpleAverage($rated->pluck('row_average'));
        }

        return $this->weightedCoreAverage($rated);
    }

    private function simpleAverage($values): ?float
    {
        $values = collect($values)->filter(fn ($v) => $v !== null);

        return $values->isEmpty() ? null : round((float) $values->avg(), 2);
    }
}

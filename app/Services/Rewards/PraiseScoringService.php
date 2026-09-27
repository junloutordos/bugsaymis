<?php

namespace App\Services\Rewards;

use App\Models\PraiseAwardCriterion;
use App\Models\PraiseAwardType;
use App\Models\PraiseCommitteeMember;
use App\Models\PraiseCriterionScore;
use App\Models\PraiseNomination;
use App\Models\PraiseSurveyRoster;

class PraiseScoringService
{
    private const POINT_LOOKUP_MAX = 5;

    public function criterionAverages(PraiseNomination $nomination): array
    {
        return $nomination->criterionScores()
            ->selectRaw('criterion_id, AVG(score) as avg_score')
            ->groupBy('criterion_id')
            ->pluck('avg_score', 'criterion_id')
            ->map(fn ($v) => round((float) $v, 2))
            ->toArray();
    }

    public function classify(PraiseAwardType $awardType, array $extraFields): ?array
    {
        $rule = $awardType->classification_rule;
        if (! $rule) {
            return null;
        }

        $value = $extraFields[$rule['field']] ?? null;
        if ($value === null) {
            return null;
        }

        foreach ($rule['bands'] as $band) {
            $min = $band['min'] ?? null;
            $max = $band['max'] ?? null;
            if (($min === null || $value >= $min) && ($max === null || $value <= $max)) {
                return ['tier' => $band['label'], 'value' => $value, 'field' => $rule['field']];
            }
        }

        return null;
    }

    public function sourceAverage(PraiseNomination $nomination, int $criterionId, string $source): ?float
    {
        $avg = $nomination->criterionScores()
            ->where('criterion_id', $criterionId)
            ->where('rater_source', $source)
            ->avg('score');

        return $avg !== null ? round((float) $avg, 2) : null;
    }

    public function weightedSourceAverage(PraiseNomination $nomination, PraiseAwardCriterion $criterion): float
    {
        $student = $this->sourceAverage($nomination, $criterion->id, 'student') ?? 0.0;
        $teacherAuh = $this->sourceAverage($nomination, $criterion->id, 'teacher_auh') ?? 0.0;

        return round($student * 0.60 + $teacherAuh * 0.40, 2);
    }

    public function rankNormalizedContribution(PraiseNomination $nomination, PraiseAwardCriterion $criterion): float
    {
        $ownAverage = $this->criterionAverages($nomination)[$criterion->id] ?? 0.0;

        $maxAverage = PraiseCriterionScore::query()
            ->join('praise_nominations', 'praise_nominations.id', '=', 'praise_criterion_scores.nomination_id')
            ->where('praise_criterion_scores.criterion_id', $criterion->id)
            ->where('praise_nominations.award_type_id', $nomination->award_type_id)
            ->where('praise_nominations.period', $nomination->period)
            ->selectRaw('praise_criterion_scores.nomination_id, AVG(praise_criterion_scores.score) as avg_score')
            ->groupBy('praise_criterion_scores.nomination_id')
            ->get()
            ->max('avg_score');

        if (! $maxAverage) {
            return 0.0;
        }

        return round(($ownAverage / (float) $maxAverage) * (float) $criterion->weight, 2);
    }

    public function pointLookupContribution(PraiseNomination $nomination, PraiseAwardCriterion $criterion): float
    {
        $points = $this->criterionAverages($nomination)[$criterion->id] ?? 0.0;
        $pct = ($points / self::POINT_LOOKUP_MAX) * 100;

        return round($pct * ((float) $criterion->weight / 100), 2);
    }

    public function weightedTotal(PraiseNomination $nomination): float
    {
        $averages = $this->criterionAverages($nomination);
        $total = 0.0;

        foreach ($nomination->awardType->criteria as $criterion) {
            $total += match ($criterion->scoringMethod()) {
                'rank_normalized' => $this->rankNormalizedContribution($nomination, $criterion),
                'point_lookup' => $this->pointLookupContribution($nomination, $criterion),
                'weighted_source_average' => round($this->weightedSourceAverage($nomination, $criterion) * ((float) $criterion->weight / 100), 2),
                default => ($averages[$criterion->id] ?? 0.0) * ((float) $criterion->weight / 100),
            };
        }

        return round($total, 2);
    }

    public function distinctRatersWhoScoredAllCriteria(PraiseNomination $nomination): int
    {
        $committeeRatedIds = $nomination->awardType->criteria->filter(fn ($c) => $c->entryMode() === 'committee_rated')->pluck('id');
        if ($committeeRatedIds->isEmpty()) {
            return 0;
        }

        return $nomination->criterionScores()
            ->whereIn('criterion_id', $committeeRatedIds)
            ->selectRaw('rater_id, COUNT(DISTINCT criterion_id) as scored')
            ->groupBy('rater_id')
            ->havingRaw('COUNT(DISTINCT criterion_id) >= ?', [$committeeRatedIds->count()])
            ->get()
            ->count();
    }

    public function rosterProgress(PraiseNomination $nomination, PraiseAwardCriterion $criterion): array
    {
        $roster = PraiseSurveyRoster::where('nomination_id', $nomination->id)->where('criterion_id', $criterion->id)->get();

        $responded = $roster->filter(fn ($row) => $row->hasResponded())->count();

        return ['total' => $roster->count(), 'responded' => $responded];
    }

    public function manualEntryCriteriaComplete(PraiseNomination $nomination): bool
    {
        $manualEntryCriteria = $nomination->awardType->criteria->filter(fn ($c) => $c->entryMode() === 'manual_entry');

        foreach ($manualEntryCriteria as $criterion) {
            $rule = $criterion->participationRule();

            if ($rule !== null) {
                $progress = $this->rosterProgress($nomination, $criterion);

                if ($rule['type'] === 'all_respondents') {
                    if ($progress['total'] === 0 || $progress['responded'] < $progress['total']) {
                        return false;
                    }
                    continue;
                }

                if ($rule['type'] === 'percentage') {
                    $needed = (int) ceil($progress['total'] * ($rule['value'] / 100));
                    if ($progress['total'] === 0 || $progress['responded'] < $needed) {
                        return false;
                    }
                    continue;
                }
            }

            if ($criterion->scoringMethod() === 'weighted_source_average') {
                if ($this->sourceAverage($nomination, $criterion->id, 'student') === null
                    || $this->sourceAverage($nomination, $criterion->id, 'teacher_auh') === null) {
                    return false;
                }

                continue;
            }

            if (! $nomination->criterionScores()->where('criterion_id', $criterion->id)->exists()) {
                return false;
            }
        }

        return true;
    }

    public function ratersMeetingComposition(PraiseNomination $nomination): array
    {
        $composition = $nomination->awardType->rater_composition ?? [];
        $singleRole = count($composition) === 1;
        $committeeRatedIds = $nomination->awardType->criteria->filter(fn ($c) => $c->entryMode() === 'committee_rated')->pluck('id');
        $criterionCount = $committeeRatedIds->count();

        $completeRaterIds = $nomination->criterionScores()
            ->whereIn('criterion_id', $committeeRatedIds)
            ->selectRaw('rater_id, COUNT(DISTINCT criterion_id) as scored')
            ->groupBy('rater_id')
            ->havingRaw('COUNT(DISTINCT criterion_id) >= ?', [$criterionCount])
            ->pluck('rater_id');

        $progress = [];
        $met = true;
        foreach ($composition as $role => $required) {
            $count = PraiseCommitteeMember::activeSpecialistsFor($nomination->award_type_id, $singleRole ? null : $role)
                ->whereIn('user_id', $completeRaterIds)
                ->count();
            $progress[$role] = ['required' => $required, 'complete' => $count];
            if ($count < $required) {
                $met = false;
            }
        }

        return ['met' => $met, 'progress' => $progress];
    }
}

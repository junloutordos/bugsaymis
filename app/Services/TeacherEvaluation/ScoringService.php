<?php

namespace App\Services\TeacherEvaluation;

use App\Models\TeacherEvaluation\Form;

class ScoringService
{
    /** @return array<int, array{id:int, weight:int, item_ids:int[]}> */
    public function sectionsFor(Form $form): array
    {
        return $form->sections()->with('items:id,section_id')->get()->map(fn ($s) => [
            'id' => (int) $s->id,
            'weight' => (int) $s->weight,
            'item_ids' => $s->items->pluck('id')->map(fn ($i) => (int) $i)->all(),
        ])->all();
    }

    /**
     * @param  array<int,float>  $itemMeans  [itemId => mean]
     * @return array<int,float|null>
     */
    public function sectionMeans(array $itemMeans, array $sections): array
    {
        $out = [];
        foreach ($sections as $s) {
            $vals = [];
            foreach ($s['item_ids'] as $id) {
                if (isset($itemMeans[$id])) {
                    $vals[] = (float) $itemMeans[$id];
                }
            }
            $out[$s['id']] = $vals ? array_sum($vals) / count($vals) : null;
        }

        return $out;
    }

    public function gwa(array $sectionMeans, array $sections): ?float
    {
        $num = 0.0;
        $den = 0;
        foreach ($sections as $s) {
            $m = $sectionMeans[$s['id']] ?? null;
            if ($m === null) {
                continue;
            }
            $num += $m * $s['weight'];
            $den += $s['weight'];
        }

        return $den > 0 ? $num / $den : null;
    }

    /** @param array<int, array{mean:float, weight:int|float}> $parts */
    public function weightedOverall(array $parts): ?float
    {
        $num = 0.0;
        $den = 0.0;
        foreach ($parts as $p) {
            $num += $p['mean'] * $p['weight'];
            $den += $p['weight'];
        }

        return $den > 0 ? $num / $den : null;
    }

    public function round(?float $v): ?float
    {
        return $v === null ? null : round($v, 2, PHP_ROUND_HALF_UP);
    }
}

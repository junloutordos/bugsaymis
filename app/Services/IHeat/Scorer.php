<?php

namespace App\Services\IHeat;

use InvalidArgumentException;

/**
 * Pure iHEAT computation (DOST workbook, "Final SAMPLE CALCULATOR"):
 * index = A×wA + B×wB + C×wC + D×wD + E×wE, High Risk when above 3.00.
 *
 * Weights are whole-number percents, so the sum of score × weight is an
 * integer count of hundredths — the index carries exactly two decimals and the
 * "above 3.00" test never meets float noise.
 */
class Scorer
{
    public const HIGH = 'High Risk';
    public const LOW  = 'Low Risk';

    /**
     * @param  array $rubric  A rubric as returned by DefaultRubric::get()
     * @param  array $answers ['a'=>1..5,'b'=>[type=>1..5],'c'=>1..5,'d'=>1..5,'e'=>[conditionKey,…]]
     * @return array{a:int,b:int,c:int,d:int,e:int,e_points:int,index:float,category:string}
     */
    public function score(array $rubric, array $answers): array
    {
        $this->validateWeights($rubric['weights']);

        $a = $this->level($answers['a'] ?? null, 'Nature of Work');
        $c = $this->level($answers['c'] ?? null, 'Severity of Potential Harm');
        $d = $this->level($answers['d'] ?? null, 'Residual Risk');

        $b = 0;
        foreach ($rubric['b'] as $type) {
            $b = max($b, $this->level($answers['b'][$type['key']] ?? null, $type['label']));
        }

        $points = $this->points($rubric['e'], (array) ($answers['e'] ?? []));
        $e      = $this->band($rubric['e_bands'], $points);

        $w = $rubric['weights'];
        $hundredths = $a * $w['a'] + $b * $w['b'] + $c * $w['c'] + $d * $w['d'] + $e * $w['e'];

        return [
            'a' => $a, 'b' => $b, 'c' => $c, 'd' => $d, 'e' => $e, 'e_points' => $points,
            'index'    => round($hundredths / 100, 2),
            'category' => $hundredths > 300 ? self::HIGH : self::LOW,
        ];
    }

    /** Five whole-number percents (a–e) that total exactly 100. */
    public function validateWeights(array $weights): void
    {
        $total = 0;
        foreach (['a', 'b', 'c', 'd', 'e'] as $key) {
            $w = $weights[$key] ?? null;
            if (! is_numeric($w) || (float) $w != (int) $w || (int) $w < 0) {
                throw new InvalidArgumentException('Each weight must be a whole-number percent.');
            }
            $total += (int) $w;
        }
        if ($total !== 100) {
            throw new InvalidArgumentException("Weights must total 100% (they total {$total}%).");
        }
    }

    private function level(mixed $value, string $label): int
    {
        if (! is_int($value) && ! (is_string($value) && ctype_digit($value))) {
            throw new InvalidArgumentException("Please answer {$label}.");
        }
        $value = (int) $value;
        if ($value < 1 || $value > 5) {
            throw new InvalidArgumentException("{$label} must be scored from 1 to 5.");
        }

        return $value;
    }

    private function points(array $groups, array $checked): int
    {
        $known = [];
        foreach ($groups as $group) {
            foreach ($group['items'] as $item) {
                $known[$item['key']] = $group['points'];
            }
        }

        $points = 0;
        foreach (array_unique($checked) as $key) {
            if (! isset($known[$key])) {
                throw new InvalidArgumentException('Unknown hazard condition selected.');
            }
            $points += $known[$key];
        }

        return $points;
    }

    private function band(array $bands, int $points): int
    {
        foreach ($bands as [$maxPoints, $score]) {
            if ($points <= $maxPoints) {
                return $score;
            }
        }

        return 5;
    }
}

<?php

namespace App\Services\Atlas\Dyna;

use Illuminate\Support\Str;

/** Shared name matching for the finders: any word order, titles, initials, accents and small typos. Scores 0-100; under 40 is no match. */
trait MatchesNames
{
    private const TITLES = ['dr', 'mr', 'mrs', 'ms', 'miss', 'sir', 'maam', 'madam', 'engr', 'atty', 'prof', 'hon', 'jr', 'sr', 'ii', 'iii', 'iv', 'phd', 'mba', 'ma', 'lpt', 'cpa'];

    /** @return list<string> lower-case words without accents, titles, punctuation or one-letter initials */
    protected function tokens(string $text): array
    {
        $plain = Str::of(Str::ascii($text))->lower()->replaceMatches('/[^a-z0-9 ]+/', ' ')->squish()->toString();

        return collect(explode(' ', $plain))
            ->reject(fn ($w) => $w === '' || mb_strlen($w) < 2 || in_array($w, self::TITLES, true))->values()->all();
    }

    protected function scoreName(array $query, string $fullName, string $nickname = ''): int
    {
        $name = $this->tokens($fullName.' '.$nickname);
        if ($query === [] || $name === []) {
            return 0;
        }
        $joined = implode('', $name);

        // Whole name typed in any order, with or without the middle name.
        $queryJoined = implode('', $query);
        if ($this->sorted($query) === $this->sorted($this->tokens($fullName))) {
            return 100;
        }
        if ($queryJoined === $joined || str_contains($joined, $queryJoined) && mb_strlen($queryJoined) >= 6) {
            return 85; // "delacruz", "juandelacruz"
        }

        $best = 100;
        foreach ($query as $q) {
            $word = 0;
            foreach ($name as $n) {
                $word = max($word, match (true) {
                    $q === $n => 90,
                    str_starts_with($n, $q) => 75,
                    str_contains($n, $q) && mb_strlen($q) >= 4 => 60,
                    mb_strlen($q) >= 4 && levenshtein($q, $n) <= (mb_strlen($q) >= 7 ? 2 : 1) => 45,
                    // a name typed as one word, e.g. "delacruz", against separate words
                    mb_strlen($q) >= 6 && str_contains($joined, $q) => 70,
                    default => 0,
                });
            }
            if ($word === 0) {
                return 0;
            }
            $best = min($best, $word);
        }

        return $best;
    }

    protected function sorted(array $words): array
    {
        sort($words);

        return $words;
    }
}

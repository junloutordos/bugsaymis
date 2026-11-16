<?php

namespace App\Services\Atlas\Dyna;

use App\Models\User;
use Illuminate\Support\Str;

/**
 * Finds the employee a person means, however they typed it: any word order, commas, titles, middle initials, accents,
 * a nickname, an email, an employee or badge number, and small typos. Searches only the people the asker may see
 * (DynaScope). Never guesses between two people: it says which ones match so the asker can choose.
 */
class EmployeeFinder
{
    private const TITLES = ['dr', 'mr', 'mrs', 'ms', 'miss', 'sir', 'maam', 'madam', 'engr', 'atty', 'prof', 'hon', 'jr', 'sr', 'ii', 'iii', 'iv', 'phd', 'mba', 'ma', 'lpt', 'cpa'];

    public function __construct(private readonly DynaScope $scope) {}

    /** @return array{status:'found',user:User}|array{status:'ambiguous',candidates:list<array<string,mixed>>}|array{status:'none'} */
    public function find(User $viewer, string $typed, string|array|null $allPermission = null): array
    {
        $typed = trim($typed);
        $tokens = $this->tokens($typed);
        if ($typed === '' || ($tokens === [] && ! str_contains($typed, '@'))) {
            return ['status' => 'none'];
        }

        $pool = User::employees()->where('status', '<>', 'inactive')->with('division:id,division_name');
        $this->scope->applyToUsers($pool, $viewer, $allPermission);
        $pool = $pool->get();

        // An email, employee number or badge number is exact: it settles who is meant.
        $exact = $pool->first(fn (User $u) => $this->same($typed, [$u->email, $u->employee_no ?? null, $u->badge_id ?? null]));
        if ($exact) {
            return ['status' => 'found', 'user' => $exact];
        }

        $scored = $pool->map(fn (User $u) => ['user' => $u, 'score' => $this->score($tokens, $u)])
            ->filter(fn ($r) => $r['score'] >= 40)
            ->sortByDesc('score')->values();

        if ($scored->isEmpty()) {
            return ['status' => 'none'];
        }

        $best = $scored->first()['score'];
        $top = $scored->where('score', $best);
        if ($top->count() === 1 && ($best >= 60 || $scored->count() === 1)) {
            return ['status' => 'found', 'user' => $top->first()['user']];
        }

        return ['status' => 'ambiguous', 'candidates' => $scored->take(6)->map(fn ($r) => [
            'name' => $r['user']->name, 'position' => $r['user']->position, 'division' => $r['user']->division?->division_name, 'email' => $r['user']->email,
        ])->all()];
    }

    private function same(string $typed, array $values): bool
    {
        $t = mb_strtolower(trim($typed));

        return collect($values)->filter()->contains(fn ($v) => mb_strtolower(trim((string) $v)) === $t);
    }

    /** @return list<string> lower-case words without accents, titles, punctuation or one-letter initials */
    private function tokens(string $text): array
    {
        $plain = Str::of(Str::ascii($text))->lower()->replaceMatches('/[^a-z0-9 ]+/', ' ')->squish()->toString();

        return collect(explode(' ', $plain))
            ->reject(fn ($w) => $w === '' || mb_strlen($w) < 2 || in_array($w, self::TITLES, true))->values()->all();
    }

    private function score(array $query, User $u): int
    {
        $name = $this->tokens($u->name.' '.($u->nickname ?? ''));
        if ($query === [] || $name === []) {
            return 0;
        }
        $joined = implode('', $name);

        // Whole name typed in any order, with or without the middle name.
        $queryJoined = implode('', $query);
        if ($this->sorted($query) === $this->sorted($this->tokens($u->name))) {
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

    private function sorted(array $words): array
    {
        sort($words);

        return $words;
    }
}

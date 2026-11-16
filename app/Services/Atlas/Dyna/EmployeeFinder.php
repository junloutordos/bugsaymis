<?php

namespace App\Services\Atlas\Dyna;

use App\Models\User;

/**
 * Finds the employee a person means, however they typed it: any word order, commas, titles, middle initials, accents,
 * a nickname, an email, an employee or badge number, and small typos. Searches only the people the asker may see
 * (DynaScope). Never guesses between two people: it says which ones match so the asker can choose.
 */
class EmployeeFinder
{
    use MatchesNames;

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

        $scored = $pool->map(fn (User $u) => ['user' => $u, 'score' => $this->scoreName($tokens, $u->name, $u->nickname ?? '')])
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
}

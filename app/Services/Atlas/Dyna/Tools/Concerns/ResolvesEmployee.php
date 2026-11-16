<?php

namespace App\Services\Atlas\Dyna\Tools\Concerns;

use App\Models\User;
use App\Services\Atlas\Dyna\DynaScope;

/** Lets the Administrator and OCD (campus-wide scope) ask about a named employee; everyone else only ever gets themselves. */
trait ResolvesEmployee
{
    /** @return array{0:?User,1:?array} the person to look up, or an error/clarification array. */
    protected function subject(User $user, array $input): array
    {
        $who = trim((string) ($input['employee'] ?? ''));
        if ($who === '') {
            return [$user, null];
        }
        if (app(DynaScope::class)->level($user) !== DynaScope::ALL) {
            return [null, ['error' => 'You can only look up your own records here.']];
        }

        $found = app(\App\Services\Atlas\Dyna\EmployeeFinder::class)->find($user, $who);
        if ($found['status'] === 'none') {
            return [null, ['error' => "I couldn't find an employee matching \"{$who}\"."]];
        }
        if ($found['status'] === 'ambiguous') {
            return [null, ['clarify' => 'Several employees match. Which one?', 'candidates' => array_map(fn ($c) => $c['name'].($c['position'] ? ' - '.$c['position'] : '').($c['division'] ? ', '.$c['division'] : ''), $found['candidates'])]];
        }

        return [$found['user'], null];
    }
}

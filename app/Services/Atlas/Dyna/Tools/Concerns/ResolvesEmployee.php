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

        $like = '%'.addcslashes($who, '\\%_').'%';
        $matches = User::employees()->where('status', '<>', 'inactive')
            ->where(fn ($q) => $q->where('name', 'like', $like)->orWhere('employee_no', $who))->limit(6)->get(['id', 'name', 'employee_no']);

        if ($matches->isEmpty()) {
            return [null, ['error' => "I couldn't find an employee matching \"{$who}\"."]];
        }
        if ($matches->count() > 1) {
            return [null, ['clarify' => 'Several employees match. Which one?', 'candidates' => $matches->map(fn ($u) => $u->name.($u->employee_no ? " ({$u->employee_no})" : ''))->all()]];
        }

        return [$matches->first(), null];
    }
}

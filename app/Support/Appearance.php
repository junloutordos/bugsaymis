<?php

namespace App\Support;

use App\Models\User;
use App\Services\Impersonation\ImpersonationService;
use Illuminate\Http\Request;

/** Night mode: what the current request may show, and which pages are always light. */
class Appearance
{
    /** @return array{mode: string, available: bool, excluded: string[]} */
    public static function for(?User $user, Request $request): array
    {
        // A view-as session stays light so nobody sees or changes another person's choice.
        $available = $user !== null
            && $user->isEmployeeAccount()
            && ! app(ImpersonationService::class)->isActive($request);

        return [
            'mode' => ($available ? $user->appearance : null) ?? 'light',
            'available' => $available,
            'at' => now()->getTimestampMs(), // lets the browser ignore props replayed from history
            'excluded' => config('appearance.excluded'),
        ];
    }

    public static function excludes(string $component): bool
    {
        foreach (config('appearance.excluded') as $pattern) {
            if (preg_match('~'.$pattern.'~', $component)) {
                return true;
            }
        }

        return false;
    }
}

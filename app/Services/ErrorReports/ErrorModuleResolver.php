<?php

namespace App\Services\ErrorReports;

use Illuminate\Support\Str;

/** Maps a route name (hr.leave.store) to the module registry key (leave), using each module's route_name prefix. */
class ErrorModuleResolver
{
    public function keyFor(?string $routeName): ?string
    {
        if (! $routeName) {
            return null;
        }

        $best = null;
        $bestLen = 0;
        foreach (config('atlas-modules.modules', []) as $module) {
            $entry = $module['route_name'] ?? null;
            if (! $entry || empty($module['key'])) {
                continue;
            }
            $prefix = str_contains($entry, '.') ? Str::beforeLast($entry, '.') : $entry;
            if (($routeName === $entry || str_starts_with($routeName, $prefix.'.')) && strlen($prefix) > $bestLen) {
                $best = $module['key'];
                $bestLen = strlen($prefix);
            }
        }

        return $best;
    }
}

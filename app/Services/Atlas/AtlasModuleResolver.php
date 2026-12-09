<?php

namespace App\Services\Atlas;

use Illuminate\Support\Str;

/**
 * Maps a route name ("hr.leave.applications.show") to the module it belongs to
 * ("leave" / "Leave Applications"), using the route_name of each entry in
 * config/atlas-modules.php as a prefix ("hr.leave.index" → "hr.leave").
 */
class AtlasModuleResolver
{
    /** @var array<string, array{key: string, name: string}>|null prefix => module */
    private ?array $prefixes = null;

    /**
     * @return array{key: string, name: string}|null
     */
    public function resolve(?string $routeName): ?array
    {
        // Laravel names unnamed routes "generated::<random>" once routes are cached (Livewire assets,
        // /up, /broadcasting/auth). They belong to no module and each is unique, so never count them.
        if (! $routeName || str_starts_with($routeName, 'generated::')) {
            return null;
        }

        $best = null;
        $bestLen = 0;
        foreach ($this->prefixes() as $prefix => $module) {
            $len = strlen($prefix);
            if ($len > $bestLen && ($routeName === $prefix || str_starts_with($routeName, $prefix.'.'))) {
                $best = $module;
                $bestLen = $len;
            }
        }

        if ($best) {
            return $best;
        }

        $first = Str::before($routeName, '.');

        return ['key' => $first, 'name' => Str::headline($first)];
    }

    private function prefixes(): array
    {
        if ($this->prefixes !== null) {
            return $this->prefixes;
        }

        $map = [];
        foreach ((array) config('atlas-modules.modules', []) as $module) {
            $route = $module['route_name'] ?? null;
            if (! $route || empty($module['key']) || empty($module['name'])) {
                continue;
            }
            $segments = explode('.', $route);
            // "hr.leave.index" → "hr.leave"; a bare "pds.my" → "pds".
            array_pop($segments);
            $prefix = implode('.', $segments);
            if ($prefix === '') {
                continue;
            }
            $map[$prefix] ??= ['key' => $module['key'], 'name' => $module['name']];
        }

        return $this->prefixes = $map;
    }
}

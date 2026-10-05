<?php

namespace App\Services\Reports;

use App\Models\User;

final class ReportRegistry
{
    /** @var array<string,ReportDefinition>|null */
    private ?array $map = null;

    /** @return array<string,ReportDefinition> */
    public function all(): array
    {
        if ($this->map === null) {
            $this->map = [];
            foreach (config('reports.definitions', []) as $class) {
                $definition = app($class);
                $this->map[$definition->key()] = $definition;
            }
        }

        return $this->map;
    }

    public function find(string $key): ?ReportDefinition
    {
        return $this->all()[$key] ?? null;
    }

    /** @return array<string,ReportDefinition> */
    public function visibleTo(User $user): array
    {
        return array_filter($this->all(), fn (ReportDefinition $d) => $user->hasPermission($d->permission()));
    }
}

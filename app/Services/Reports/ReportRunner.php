<?php

namespace App\Services\Reports;

use App\Models\User;
use Illuminate\Support\Facades\Validator;

final class ReportRunner
{
    public function __construct(private ReportRegistry $registry) {}

    /** @throws \Illuminate\Validation\ValidationException */
    public function filtersFor(ReportDefinition $definition, array $input): array
    {
        $rules = ['division_id' => ['nullable', 'integer', 'exists:divisions,id']];

        if ($definition->usesDateRange()) {
            $rules['date_from'] = ['nullable', 'date_format:Y-m-d'];
            $rules['date_to'] = ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'];
        }

        foreach ($definition->filters() as $filter) {
            $rules[$filter['name']] = $filter['rules'];
        }

        $valid = Validator::make($input, $rules)->validate();

        $out = [];
        if ($definition->usesDateRange()) {
            $out['date_from'] = filled($valid['date_from'] ?? null) ? $valid['date_from'] : now()->startOfMonth()->toDateString();
            $out['date_to'] = filled($valid['date_to'] ?? null) ? $valid['date_to'] : now()->endOfMonth()->toDateString();
        }
        $out['division_id'] = filled($valid['division_id'] ?? null) ? (int) $valid['division_id'] : null;

        foreach ($definition->filters() as $filter) {
            $out[$filter['name']] = filled($valid[$filter['name']] ?? null) ? $valid[$filter['name']] : ($filter['default'] ?? null);
        }

        return $out;
    }

    public function run(ReportDefinition $definition, array $filters, User $viewer): ReportResult
    {
        $rows = $definition->rows($filters, $viewer)->values();

        return new ReportResult($definition->columns(), $rows, $definition->summary($rows), $definition->chart($rows));
    }
}

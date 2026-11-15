<?php

namespace App\Services\Atlas\Dyna\Tools\Concerns;

/** Helpers for tools that hand Atlas a card to draw (see DynaOrchestratorService: a tool result's `ui` key). */
trait BuildsCards
{
    /**
     * @param  array<int, array{key:string,label:string,format?:string,align?:string}>  $columns
     * @param  array<int, array<string, mixed>>  $rows
     */
    protected function tableCard(string $title, array $columns, array $rows, ?array $totals = null, ?string $note = null, ?string $csvName = null): array
    {
        return array_filter([
            'type' => 'table',
            'title' => $title,
            'note' => $note,
            'columns' => $columns,
            'rows' => array_values($rows),
            'totals' => $totals,
            'csv_name' => $csvName ?? $title,
        ], fn ($v) => $v !== null);
    }

    /** @param  array<int, array{label:string,value:string,hint?:string,delta?:array}>  $items */
    protected function metricsCard(array $items): array
    {
        return ['type' => 'metrics', 'items' => array_values($items)];
    }

    /** Whole days to one decimal, trailing zero dropped (12.5, 3). */
    protected function days(float|int|string|null $n): float
    {
        return round((float) $n, 2);
    }
}

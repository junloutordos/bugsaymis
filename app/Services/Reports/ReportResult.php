<?php

namespace App\Services\Reports;

use Illuminate\Support\Collection;

final class ReportResult
{
    public function __construct(
        public readonly array $columns,
        public readonly Collection $rows,
        public readonly array $summary,
        public readonly ?array $chart,
    ) {}

    public function toArray(): array
    {
        return [
            'columns' => $this->columns,
            'rows'    => $this->rows->values()->all(),
            'summary' => $this->summary,
            'chart'   => $this->chart,
        ];
    }
}

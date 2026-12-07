<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/** My Signature Activity as a workbook: the activity itself, and a second sheet saying whose it is and which filters applied. */
class SignatureActivityExport implements WithMultipleSheets
{
    public function __construct(private iterable $rows, private string $name, private array $summary, private array $filters, private string $generatedBy) {}

    public function sheets(): array
    {
        return [
            new SignatureActivitySheet($this->rows),
            new SignatureActivityAboutSheet($this->name, $this->summary, $this->filters, $this->generatedBy),
        ];
    }
}

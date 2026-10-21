<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/** One sheet per grade level. */
class TeachersByGradeExport implements WithMultipleSheets
{
    public function __construct(private array $groups, private string $termLabel) {}

    public function sheets(): array
    {
        $sheets = array_map(fn ($g) => new TeachersByGradeSheet($g, $this->termLabel), $this->groups);

        return $sheets ?: [new TeachersByGradeSheet(null, $this->termLabel)];
    }
}

<?php

namespace App\Services\Reports;

use App\Models\User;
use Illuminate\Support\Collection;

abstract class ReportDefinition
{
    abstract public function key(): string;

    abstract public function title(): string;

    abstract public function description(): string;

    /** One of ReportCategory::HR|ATTENDANCE|LEAVE|PAYROLL */
    abstract public function category(): string;

    /** @return array<int,array{key:string,label:string,format:string,align?:string}> */
    abstract public function columns(): array;

    /** @return Collection<int,array<string,mixed>> each row holds every column key */
    abstract public function rows(array $filters, User $viewer): Collection;

    public function permission(): string
    {
        return ReportCategory::all()[$this->category()]['permission'];
    }

    public function usesDateRange(): bool
    {
        return true;
    }

    /** Extra filters: ['name','label','type'=>'select|number','options'=>[['value','label']],'default','rules'=>[]] */
    public function filters(): array
    {
        return [];
    }

    /** @return array<int,array{label:string,value:mixed,format:string}> */
    public function summary(Collection $rows): array
    {
        return [];
    }

    /** @return array{type:string,labels:array,datasets:array}|null */
    public function chart(Collection $rows): ?array
    {
        return null;
    }
}

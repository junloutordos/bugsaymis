<?php

namespace Tests\Feature\Reports;

use App\Services\Reports\ReportCategory;
use App\Services\Reports\ReportRegistry;
use App\Services\Reports\ReportRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesReportViewers;
use Tests\TestCase;

class ReportRegistryContractTest extends TestCase
{
    use CreatesReportViewers, RefreshDatabase;

    private const FORMATS = ['text', 'int', 'decimal', 'money', 'date', 'minutes'];

    public function test_every_registered_report_honours_the_contract_on_an_empty_database(): void
    {
        $registry = new ReportRegistry;
        $runner = new ReportRunner($registry);
        $viewer = $this->viewerWith(['reports.hr', 'reports.attendance', 'reports.leave', 'reports.payroll', 'reports.all-divisions']);

        $keys = [];
        foreach ($registry->all() as $key => $definition) {
            $this->assertSame($key, $definition->key());
            $this->assertNotContains($key, $keys, "duplicate key {$key}");
            $keys[] = $key;
            $this->assertArrayHasKey($definition->category(), ReportCategory::all(), $key);
            $this->assertNotSame('', $definition->title());
            $this->assertNotSame('', $definition->description());
            $this->assertNotEmpty($definition->columns(), $key);
            foreach ($definition->columns() as $column) {
                $this->assertArrayHasKey('key', $column);
                $this->assertArrayHasKey('label', $column);
                $this->assertContains($column['format'], self::FORMATS, "{$key}.{$column['key']}");
            }

            $result = $runner->run($definition, $runner->filtersFor($definition, []), $viewer);
            $this->assertCount(0, $result->rows, "{$key} should be empty on an empty database");
            $this->assertIsArray($result->summary);
        }
    }

    public function test_visible_to_filters_by_category_permission(): void
    {
        $registry = new ReportRegistry;
        $leaveOnly = $this->viewerWith(['reports.leave']);

        foreach ($registry->visibleTo($leaveOnly) as $definition) {
            $this->assertSame('leave', $definition->category());
        }
    }
}

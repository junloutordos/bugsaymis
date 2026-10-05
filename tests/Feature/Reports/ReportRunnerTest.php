<?php

namespace Tests\Feature\Reports;

use App\Models\User;
use App\Services\Reports\ReportCategory;
use App\Services\Reports\ReportDefinition;
use App\Services\Reports\ReportRegistry;
use App\Services\Reports\ReportRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Tests\Support\CreatesReportViewers;
use Tests\TestCase;

class FakeReport extends ReportDefinition
{
    public function key(): string { return 'fake'; }
    public function title(): string { return 'Fake'; }
    public function description(): string { return 'Fake report'; }
    public function category(): string { return ReportCategory::HR; }
    public function filters(): array
    {
        return [['name' => 'mode', 'label' => 'Mode', 'type' => 'select', 'default' => 'a', 'rules' => ['nullable', 'in:a,b'], 'options' => [['value' => 'a', 'label' => 'A'], ['value' => 'b', 'label' => 'B']]]];
    }
    public function columns(): array { return [['key' => 'n', 'label' => 'N', 'format' => 'int']]; }
    public function rows(array $filters, User $viewer): Collection { return collect([['n' => 1], ['n' => 2]]); }
    public function summary(Collection $rows): array { return [['label' => 'Total', 'value' => $rows->sum('n'), 'format' => 'int']]; }
}

class ReportRunnerTest extends TestCase
{
    use CreatesReportViewers, RefreshDatabase;

    public function test_defaults_are_resolved(): void
    {
        $filters = (new ReportRunner(new ReportRegistry))->filtersFor(new FakeReport, []);

        $this->assertSame(now()->startOfMonth()->toDateString(), $filters['date_from']);
        $this->assertSame(now()->endOfMonth()->toDateString(), $filters['date_to']);
        $this->assertNull($filters['division_id']);
        $this->assertSame('a', $filters['mode']);
    }

    public function test_empty_strings_fall_back_to_defaults(): void
    {
        $filters = (new ReportRunner(new ReportRegistry))->filtersFor(new FakeReport, ['division_id' => '', 'mode' => '']);

        $this->assertNull($filters['division_id']);
        $this->assertSame('a', $filters['mode']);
    }

    public function test_date_to_before_date_from_is_rejected(): void
    {
        $this->expectException(ValidationException::class);
        (new ReportRunner(new ReportRegistry))->filtersFor(new FakeReport, ['date_from' => '2026-05-10', 'date_to' => '2026-05-01']);
    }

    public function test_unknown_extra_filter_value_is_rejected(): void
    {
        $this->expectException(ValidationException::class);
        (new ReportRunner(new ReportRegistry))->filtersFor(new FakeReport, ['mode' => 'zzz']);
    }

    public function test_run_returns_rows_summary_and_null_chart(): void
    {
        $runner = new ReportRunner(new ReportRegistry);
        $result = $runner->run(new FakeReport, $runner->filtersFor(new FakeReport, []), $this->viewerWith(['reports.hr']));

        $this->assertCount(2, $result->toArray()['rows']);
        $this->assertSame(3, $result->summary[0]['value']);
        $this->assertNull($result->chart);
    }
}

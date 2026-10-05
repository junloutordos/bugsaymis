<?php

namespace Tests\Feature\Reports;

use App\Models\User;
use App\Services\Reports\ReportCategory;
use App\Services\Reports\ReportDefinition;
use App\Services\Reports\ReportExportService;
use App\Services\Reports\ReportFormatter;
use App\Services\Reports\ReportResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Tests\Support\CreatesReportViewers;
use Tests\TestCase;

class ExportFakeReport extends ReportDefinition
{
    public function key(): string { return 'export-fake'; }
    public function title(): string { return 'Export Fake'; }
    public function description(): string { return 'Fake'; }
    public function category(): string { return ReportCategory::HR; }
    public function columns(): array
    {
        return [
            ['key' => 'name', 'label' => 'Name', 'format' => 'text'],
            ['key' => 'amount', 'label' => 'Amount', 'format' => 'money'],
            ['key' => 'on', 'label' => 'On', 'format' => 'date'],
        ];
    }
    public function rows(array $filters, User $viewer): Collection { return collect(); }
}

class ReportExportServiceTest extends TestCase
{
    use CreatesReportViewers, RefreshDatabase;

    private function content(\Symfony\Component\HttpFoundation\Response $response): string
    {
        return \Illuminate\Testing\TestResponse::fromBaseResponse($response)->streamedContent();
    }

    private function makeResult(array $rows): ReportResult
    {
        return new ReportResult((new ExportFakeReport)->columns(), collect($rows), [['label' => 'Rows', 'value' => count($rows), 'format' => 'int']], null);
    }

    public function test_formatter_formats_en_ph(): void
    {
        $this->assertSame('₱1,234.50', ReportFormatter::format(1234.5, 'money'));
        $this->assertSame('1,234.50', ReportFormatter::format('1234.5', 'decimal'));
        $this->assertSame('1,234', ReportFormatter::format(1234, 'int'));
        $this->assertSame('March 5, 2026', ReportFormatter::format('2026-03-05', 'date'));
        $this->assertSame('—', ReportFormatter::format(null, 'text'));
    }

    public function test_csv_has_bom_header_and_raw_values(): void
    {
        $viewer = $this->viewerWith(['reports.hr']);
        $response = app(ReportExportService::class)->csv(new ExportFakeReport, $this->makeResult([
            ['name' => 'Ana Cruz', 'amount' => 1500.5, 'on' => '2026-03-05'],
        ]), [], $viewer);

        $body = $this->content($response);

        $this->assertStringStartsWith("\xEF\xBB\xBF", $body);
        $this->assertStringContainsString('Name,Amount,On', $body);
        $this->assertStringContainsString('"Ana Cruz",1500.5,2026-03-05', $body);
        $this->assertStringContainsString('text/csv', $response->headers->get('Content-Type'));
    }

    public function test_csv_neutralises_formula_injection(): void
    {
        $viewer = $this->viewerWith(['reports.hr']);
        $response = app(ReportExportService::class)->csv(new ExportFakeReport, $this->makeResult([
            ['name' => '=HYPERLINK("http://evil")', 'amount' => -5, 'on' => '2026-03-05'],
            ['name' => '@SUM(A1)', 'amount' => 1, 'on' => '2026-03-05'],
        ]), [], $viewer);

        $body = $this->content($response);

        $this->assertStringContainsString("'=HYPERLINK", $body);
        $this->assertStringContainsString("'@SUM(A1)", $body);
        $this->assertStringContainsString(',-5,', $body); // numbers stay numbers
    }

    public function test_exports_work_with_zero_rows(): void
    {
        $viewer = $this->viewerWith(['reports.hr']);
        $service = app(ReportExportService::class);
        $empty = $this->makeResult([]);

        $this->assertStringContainsString('Name,Amount,On', $this->content($service->csv(new ExportFakeReport, $empty, [], $viewer)));
        $this->assertStringStartsWith('PK', $this->content($service->xlsx(new ExportFakeReport, $empty, [], $viewer)));
        $this->assertStringStartsWith('%PDF', $this->content($service->pdf(new ExportFakeReport, $empty, [], $viewer)));
    }

    public function test_pdf_with_rows_and_filters(): void
    {
        $viewer = $this->viewerWith(['reports.hr']);
        $response = app(ReportExportService::class)->pdf(new ExportFakeReport, $this->makeResult([
            ['name' => 'Ana Cruz', 'amount' => 1500.5, 'on' => '2026-03-05'],
        ]), ['date_from' => '2026-03-01', 'date_to' => '2026-03-31', 'division_id' => null], $viewer);

        $this->assertStringStartsWith('%PDF', $this->content($response));
        $this->assertStringContainsString('export-fake_', $response->headers->get('Content-Disposition'));
    }
}

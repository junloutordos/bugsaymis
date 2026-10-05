<?php

namespace Tests\Feature\Reports;

use App\Models\AuditLog;
use App\Models\Division;
use App\Models\ReportFavorite;
use App\Models\User;
use App\Services\Reports\ReportCategory;
use App\Services\Reports\ReportDefinition;
use App\Services\Reports\ReportScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Tests\Support\CreatesReportViewers;
use Tests\TestCase;

class ControllerFakeReport extends ReportDefinition
{
    public function key(): string { return 'ctl-fake'; }
    public function title(): string { return 'Controller Fake'; }
    public function description(): string { return 'Fake'; }
    public function category(): string { return ReportCategory::HR; }
    public function columns(): array { return [['key' => 'name', 'label' => 'Name', 'format' => 'text']]; }
    public function rows(array $filters, User $viewer): Collection
    {
        return ReportScope::employees($viewer, $filters['division_id'])->orderBy('users.name')->get()
            ->map(fn (User $u) => ['name' => $u->name]);
    }
}

class ReportCenterControllerTest extends TestCase
{
    use CreatesReportViewers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['reports.definitions' => [ControllerFakeReport::class]]);
    }

    private function hrViewer(array $extra = []): User
    {
        return $this->viewerWith(array_merge(['reports.view', 'reports.hr', 'reports.all-divisions', 'reports.export'], $extra));
    }

    public function test_catalog_lists_only_permitted_reports(): void
    {
        $this->actingAs($this->hrViewer())->get(route('reports.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('Reports/Index')->has('reports', 1)->where('reports.0.key', 'ctl-fake'));

        $leaveOnly = $this->viewerWith(['reports.view', 'reports.leave']);
        $this->actingAs($leaveOnly)->get(route('reports.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->has('reports', 0));
    }

    public function test_catalog_requires_a_report_permission(): void
    {
        $this->actingAs($this->employee())->get(route('reports.index'))->assertForbidden();
    }

    public function test_show_renders_result_and_records_a_run(): void
    {
        $viewer = $this->hrViewer();
        $this->employee(['name' => 'Ana Cruz']);

        $this->actingAs($viewer)->get(route('reports.show', 'ctl-fake'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('Reports/Show')
                ->where('report.key', 'ctl-fake')
                ->where('canExport', true)
                ->has('result.rows'));

        $this->assertDatabaseHas('report_runs', ['user_id' => $viewer->id, 'report_key' => 'ctl-fake', 'format' => 'view']);
    }

    public function test_show_forbidden_without_category_permission_and_404_for_unknown(): void
    {
        $leaveOnly = $this->viewerWith(['reports.view', 'reports.leave']);

        $this->actingAs($leaveOnly)->get(route('reports.show', 'ctl-fake'))->assertForbidden();
        $this->actingAs($this->hrViewer())->get(route('reports.show', 'nope'))->assertNotFound();
    }

    public function test_invalid_filters_fall_back_to_defaults_with_errors_shown(): void
    {
        $this->actingAs($this->hrViewer())
            ->get(route('reports.show', ['key' => 'ctl-fake', 'date_from' => '2026-05-10', 'date_to' => '2026-05-01']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->has('filterErrors.date_to'));
    }

    public function test_division_chief_cannot_read_another_division_by_query_string(): void
    {
        $cid = Division::create(['division_name' => 'CID', 'acronym' => 'CID', 'status' => 'active']);
        $fad = Division::create(['division_name' => 'FAD', 'acronym' => 'FAD', 'status' => 'active']);
        $chief = $this->viewerWith(['reports.view', 'reports.hr'], ['division_id' => $cid->id]);
        $this->employee(['division_id' => $fad->id, 'name' => 'Other Division Person']);

        $this->actingAs($chief)->get(route('reports.show', ['key' => 'ctl-fake', 'division_id' => $fad->id]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->has('result.rows', 0));
    }

    public function test_export_requires_export_permission(): void
    {
        $noExport = $this->viewerWith(['reports.view', 'reports.hr']);

        $this->actingAs($noExport)->get(route('reports.export', ['key' => 'ctl-fake', 'format' => 'csv']))->assertForbidden();
    }

    public function test_export_streams_file_writes_audit_log_and_run(): void
    {
        $viewer = $this->hrViewer();
        $this->employee(['name' => 'Ana Cruz']);

        $response = $this->actingAs($viewer)->get(route('reports.export', ['key' => 'ctl-fake', 'format' => 'csv']));

        $response->assertOk();
        $this->assertStringContainsString('Ana Cruz', $response->streamedContent());
        $log = AuditLog::where('action', 'report.exported')->first();
        $this->assertNotNull($log);
        $this->assertSame('ctl-fake', $log->new_values['report']);
        $this->assertSame('csv', $log->new_values['format']);
        $this->assertDatabaseHas('report_runs', ['user_id' => $viewer->id, 'format' => 'csv']);
    }

    public function test_export_rejects_unknown_format_and_bad_filters(): void
    {
        $viewer = $this->hrViewer();

        $this->actingAs($viewer)->get('/reports/view/ctl-fake/export/exe')->assertNotFound();
        $this->actingAs($viewer)->get(route('reports.export', ['key' => 'ctl-fake', 'format' => 'csv', 'division_id' => 'abc']))
            ->assertSessionHasErrors('division_id');
    }

    public function test_favorite_toggles(): void
    {
        $viewer = $this->hrViewer();

        $this->actingAs($viewer)->post(route('reports.favorite', 'ctl-fake'))->assertRedirect();
        $this->assertSame(1, ReportFavorite::where('user_id', $viewer->id)->count());

        $this->actingAs($viewer)->post(route('reports.favorite', 'ctl-fake'))->assertRedirect();
        $this->assertSame(0, ReportFavorite::where('user_id', $viewer->id)->count());
    }

    public function test_audit_logs_route_is_unchanged(): void
    {
        $this->assertSame('/reports/audit-logs', route('reports.audit_logs', [], false));
    }
}

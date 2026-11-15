<?php

namespace Tests\Feature\Atlas\Dyna;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Atlas\Dyna\DynaReportCatalog;
use App\Services\Atlas\Dyna\DynaToolRegistry;
use App\Services\Atlas\Dyna\Tools\FindReportTool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class DynaReportCatalogTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Route::middleware(['web', 'auth', 'permission:demo.reports.view'])->group(function () {
            Route::get('/_demo/reports/overtime', fn () => 'page')->name('demo.reports.overtime');
            Route::get('/_demo/reports/overtime/pdf', fn () => 'pdf')->name('demo.reports.overtime.pdf');
            Route::get('/_demo/reports/overtime/excel', fn () => 'xlsx')->name('demo.reports.overtime.excel');
            Route::get('/_demo/reports/overtime/print', fn () => 'print')->name('demo.reports.overtime.print');
            Route::get('/_demo/reports/record/{id}/pdf', fn () => 'pdf')->name('demo.reports.record.pdf');
        });
        Route::middleware(['web', 'auth', 'role:Administrator'])->get('/_demo/admin/export', fn () => 'x')->name('demo.admin.export');
        app('router')->getRoutes()->refreshNameLookups();
    }

    private function user(array $permissions = [], array $roles = []): User
    {
        $user = User::factory()->create();
        $role = Role::firstOrCreate(['name' => $roles[0] ?? 'Staff']);
        foreach ($permissions as $p) {
            $role->permissions()->syncWithoutDetaching([Permission::firstOrCreate(['name' => $p], ['module' => 'D', 'description' => $p])->id]);
        }
        $user->roles()->attach($role);

        return $user->fresh();
    }

    public function test_a_report_is_grouped_with_its_page_pdf_excel_and_print_variants(): void
    {
        $groups = app(DynaReportCatalog::class)->search($this->user(['demo.reports.view']), 'overtime report');

        $this->assertSame('demo.reports.overtime', $groups[0]['key']);
        $kinds = array_column($groups[0]['actions'], 'kind');
        $this->assertEqualsCanonicalizing(['open', 'pdf', 'xlsx', 'print'], $kinds);
        $this->assertSame(url('/_demo/reports/overtime/pdf'), collect($groups[0]['actions'])->firstWhere('kind', 'pdf')['url']);
    }

    public function test_someone_without_the_permission_never_sees_the_report(): void
    {
        $this->assertSame([], app(DynaReportCatalog::class)->search($this->user(), 'overtime report'));
    }

    public function test_role_gated_reports_are_hidden_from_other_roles_and_shown_to_administrators(): void
    {
        $catalog = app(DynaReportCatalog::class);

        $this->assertSame([], $catalog->search($this->user(), 'admin export'));
        $this->assertNotEmpty($catalog->search($this->user([], ['Administrator']), 'admin export'));
    }

    public function test_reports_that_need_a_specific_record_are_not_linked(): void
    {
        $groups = app(DynaReportCatalog::class)->search($this->user(['demo.reports.view']), 'record');

        $this->assertSame([], array_filter($groups, fn ($g) => $g['key'] === 'demo.reports.record'));
    }

    public function test_filters_are_added_to_the_links_and_unsafe_keys_are_dropped(): void
    {
        $groups = app(DynaReportCatalog::class)->search($this->user(['demo.reports.view']), 'overtime', ['month' => '2026-11', 'division_id' => 3, 'bad key!' => 'x', 'nested' => ['a' => 1]]);

        $pdf = collect($groups[0]['actions'])->firstWhere('kind', 'pdf')['url'];
        $this->assertStringContainsString('month=2026-11', $pdf);
        $this->assertStringContainsString('division_id=3', $pdf);
        $this->assertStringNotContainsString('bad', $pdf);
        $this->assertStringNotContainsString('nested', $pdf);
    }

    public function test_find_report_returns_a_report_card_and_says_when_nothing_matches(): void
    {
        $user = $this->user(['demo.reports.view']);
        $tool = app(FindReportTool::class);

        $out = $tool->execute($user, ['query' => 'overtime']);
        $this->assertSame('report', $out['ui'][0]['type']);
        $this->assertSame('Demo · Reports · Overtime', $out['ui'][0]['title']);
        $this->assertCount(4, $out['ui'][0]['actions']);

        $none = $tool->execute($user, ['query' => 'zzzz nothing like this']);
        $this->assertArrayHasKey('note', $none);
        $this->assertArrayNotHasKey('ui', $none);
    }

    public function test_the_real_application_catalog_is_large_and_the_tool_is_open_to_everyone(): void
    {
        $this->assertTrue(app(DynaToolRegistry::class)->allows($this->user(), 'find_report'));
        $this->assertGreaterThan(40, app(DynaReportCatalog::class)->size($this->user([], ['Administrator'])));
    }
}

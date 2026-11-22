<?php

namespace Tests\Feature;

use App\Models\ErrorReport;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ErrorReportDatatableTest extends TestCase
{
    use RefreshDatabase;

    private ?User $reporter = null;

    private function mis(): User
    {
        $perm = Permission::firstOrCreate(['name' => 'error-reports.manage'], ['module' => 'MIS']);
        $role = Role::firstOrCreate(['name' => 'MIS']);
        $role->permissions()->syncWithoutDetaching($perm);
        $u = User::factory()->create();
        $u->roles()->attach($role);

        return $u;
    }

    private function report(string $no, array $over = []): ErrorReport
    {
        $this->reporter ??= User::factory()->create(['name' => 'Ria Reporter']);

        return ErrorReport::create(array_merge([
            'report_no' => $no, 'user_id' => $this->reporter->id, 'title' => 'Title '.$no, 'description' => 'Something broke',
        ], $over));
    }

    public function test_new_filters_and_sorting(): void
    {
        $mis = $this->mis();
        $this->report('ERR-2026-0001', ['title' => 'Alpha', 'priority' => 'low', 'classification' => 'bug_in_code', 'assigned_to' => $mis->id]);
        $this->report('ERR-2026-0002', ['title' => 'Beta', 'priority' => 'critical', 'description' => 'payroll total wrong']);
        $this->actingAs($mis);

        $q = fn (array $p) => $this->get(route('error-reports.index', $p));

        $q(['assignee' => (string) $mis->id])->assertInertia(fn ($p) => $p->where('reports.total', 1)->where('reports.data.0.title', 'Alpha'));
        $q(['assignee' => 'unassigned'])->assertInertia(fn ($p) => $p->where('reports.total', 1)->where('reports.data.0.title', 'Beta'));
        $q(['classification' => 'bug_in_code'])->assertInertia(fn ($p) => $p->where('reports.total', 1));
        $q(['search' => 'payroll'])->assertInertia(fn ($p) => $p->where('reports.total', 1)->where('reports.data.0.title', 'Beta'));
        $q(['date_from' => now()->addDay()->toDateString()])->assertInertia(fn ($p) => $p->where('reports.total', 0));
        $q(['sort' => 'priority', 'dir' => 'asc'])->assertInertia(fn ($p) => $p->where('reports.data.0.title', 'Alpha'));
        $q(['sort' => 'priority', 'dir' => 'desc'])->assertInertia(fn ($p) => $p->where('reports.data.0.title', 'Beta'));
        $q(['sort' => 'title', 'dir' => 'asc'])->assertInertia(fn ($p) => $p->where('reports.data.0.title', 'Alpha'));
        $q(['sort' => 'nonsense; drop'])->assertOk(); // unknown sort ignored
    }

    public function test_export_respects_filters_and_permission(): void
    {
        $this->report('ERR-2026-0001', ['title' => '+cmd|calc', 'priority' => 'high']);
        $this->report('ERR-2026-0002', ['title' => 'Other', 'priority' => 'low']);

        $this->actingAs(User::factory()->create())->get(route('error-reports.export'))->assertForbidden();

        $this->actingAs($this->mis());
        $body = $this->get(route('error-reports.export', ['priority' => 'high']))->assertOk()->streamedContent();
        $this->assertStringContainsString('ERR-2026-0001', $body);
        $this->assertStringNotContainsString('ERR-2026-0002', $body);
        $this->assertStringContainsString("'+cmd|calc", $body);

        $this->get(route('error-reports.export', ['format' => 'xlsx']))->assertOk()
            ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');

        $this->get(route('error-reports.print.log', ['priority' => 'low']))
            ->assertInertia(fn ($p) => $p->component('ErrorReports/PrintLog')->has('reports', 1));
    }

    public function test_non_http_page_url_is_not_stored(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->postJson(route('error-reports.store'), [
            'title' => 'Broken', 'description' => 'It broke when I clicked save', 'page_url' => 'javascript:alert(1)', 'kind' => 'help_request',
        ]);

        $report = ErrorReport::where('user_id', $user->id)->first();
        $this->assertNotNull($report, 'the report itself should still be filed');
        $this->assertNull($report->page_url);
    }
}

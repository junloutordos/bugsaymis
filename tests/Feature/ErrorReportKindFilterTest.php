<?php

namespace Tests\Feature;

use App\Models\ErrorReport;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\ErrorReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ErrorReportKindFilterTest extends TestCase
{
    use RefreshDatabase;

    private User $mis;

    protected function setUp(): void
    {
        parent::setUp();
        $permission = Permission::firstOrCreate(['name' => 'error-reports.manage'], ['module' => 'MIS']);
        $role = Role::firstOrCreate(['name' => 'MIS']);
        $role->permissions()->syncWithoutDetaching($permission);
        $this->mis = User::factory()->create();
        $this->mis->roles()->attach($role);
    }

    private function report(array $o = []): ErrorReport
    {
        return ErrorReport::create($o + [
            'report_no' => 'ERR-2026-'.str_pad((string) (ErrorReport::count() + 1), 4, '0', STR_PAD_LEFT),
            'user_id' => User::factory()->create()->id, 'title' => 't', 'description' => 'Clicking Save does nothing at all.',
            'status' => 'open', 'priority' => 'medium',
        ]);
    }

    public function test_kind_filter_splits_bugs_and_help_requests(): void
    {
        $bug = $this->report(['kind' => 'bug']);
        $help = $this->report(['kind' => 'help_request']);
        $svc = app(ErrorReportService::class);

        $this->assertSame([$bug->id], $svc->filteredQuery(['kind' => 'bug'])->pluck('id')->all());
        $this->assertSame([$help->id], $svc->filteredQuery(['kind' => 'help_request'])->pluck('id')->all());
        $this->assertCount(2, $svc->filteredQuery([])->get());
    }

    public function test_evidence_filter_matches_the_evidence_level(): void
    {
        $this->report(['evidence_level' => 'server_confirmed']);
        $this->report(['evidence_level' => 'client_captured']);

        $this->assertCount(1, app(ErrorReportService::class)->filteredQuery(['evidence' => 'server_confirmed'])->get());
    }

    public function test_legacy_rows_show_as_bugs(): void
    {
        $legacy = $this->report();

        $this->assertSame('bug', app(ErrorReportService::class)->mapReport($legacy->fresh())['kind']);
        $this->assertCount(1, app(ErrorReportService::class)->filteredQuery(['kind' => 'bug'])->get());
    }

    public function test_index_defaults_to_the_bugs_tab_and_can_show_help_requests(): void
    {
        $this->report(['kind' => 'bug']);
        $this->report(['kind' => 'help_request']);
        $this->report(['kind' => 'help_request']);

        $this->actingAs($this->mis)->get(route('error-reports.index'))->assertInertia(fn (Assert $p) => $p
            ->has('reports.data', 1)->where('filters.kind', 'bug')->where('kindCounts.bug', 1)->where('kindCounts.help_request', 2));

        $this->actingAs($this->mis)->get(route('error-reports.index', ['kind' => 'help_request']))
            ->assertInertia(fn (Assert $p) => $p->has('reports.data', 2)->where('filters.kind', 'help_request'));
    }
}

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

    public function test_map_report_exposes_triage_only_when_asked_for_managers(): void
    {
        $r = $this->report([
            'triage' => ['summary' => 'Null office on the leave page', 'root_cause' => 'office() is null', 'classification' => 'bug'],
            'triage_status' => 'done', 'plan_md' => '1. Guard null', 'classification' => 'bug',
        ]);
        $svc = app(ErrorReportService::class);

        $manager = $svc->mapReport($r->fresh(), true);
        $this->assertSame('done', $manager['triage_status']);
        $this->assertSame('Null office on the leave page', $manager['triage']['summary']);
        $this->assertSame('1. Guard null', $manager['plan_md']);
        $this->assertSame('bug', $manager['classification']);

        $reporter = $svc->mapReport($r->fresh());
        foreach (['triage', 'plan_md', 'classification', 'triage_status', 'triage_error'] as $key) {
            $this->assertArrayNotHasKey($key, $reporter, "{$key} must never reach the reporter");
        }
    }

    public function test_mis_index_carries_the_analysis_but_the_reporters_page_does_not(): void
    {
        $reporter = User::factory()->create();
        $this->report(['user_id' => $reporter->id, 'triage' => ['summary' => 'Secret root cause'], 'triage_status' => 'done', 'plan_md' => '1. Fix']);

        $this->actingAs($this->mis)->get(route('error-reports.index'))
            ->assertInertia(fn (Assert $p) => $p->where('reports.data.0.triage.summary', 'Secret root cause')->where('reports.data.0.plan_md', '1. Fix'));

        $this->actingAs($reporter)->get(route('error-reports.my'))
            ->assertInertia(fn (Assert $p) => $p->missing('reports.0.triage')->missing('reports.0.plan_md'));
    }

    public function test_a_failed_analysis_is_visible_to_managers_with_its_reason(): void
    {
        $r = $this->report(['triage_status' => 'failed', 'triage_error' => 'Bedrock down']);

        $m = app(ErrorReportService::class)->mapReport($r->fresh(), true);

        $this->assertSame('failed', $m['triage_status']);
        $this->assertSame('Bedrock down', $m['triage_error']);
    }
}

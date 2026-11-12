<?php

namespace Tests\Feature;

use App\Jobs\ErrorReports\TriageErrorReportJob;
use App\Mail\ErrorReportStatusMail;
use App\Models\ErrorReport;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Atlas\Dyna\DynaBedrockClientFactory;
use App\Services\ErrorReports\ErrorTriageService;
use App\Services\ErrorReportService;
use Aws\BedrockRuntime\BedrockRuntimeClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\TestCase;

class ErrorTriageAutoActionsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    private function triage(array $over = []): array
    {
        return $over + [
            'classification' => 'how_to', 'confidence' => 'high', 'module_key' => 'leave', 'severity' => 'low', 'severity_reason' => '',
            'summary' => 's', 'root_cause' => '', 'suspected_files' => [], 'suggested_fix' => '', 'plan' => [], 'test_to_add' => '',
            'reporter_reply' => 'Open Leave in the sidebar and press New Application.', 'questions' => [], 'duplicate_of' => null,
        ];
    }

    private function report(array $o = []): ErrorReport
    {
        return ErrorReport::create($o + [
            'report_no' => 'ERR-2026-'.str_pad((string) (ErrorReport::count() + 1), 4, '0', STR_PAD_LEFT),
            'user_id' => User::factory()->create(['email' => 'rep'.uniqid().'@example.com'])->id, 'title' => 'How do I file leave',
            'description' => 'I cannot find where to file a leave.', 'status' => 'open', 'priority' => 'medium',
            'kind' => 'help_request', 'evidence_level' => 'user_described', 'triage' => $this->triage(), 'triage_status' => 'done',
        ]);
    }

    private function rules(ErrorReport $r): ErrorReport
    {
        app(ErrorReportService::class)->applyTriageRules($r->fresh());

        return $r->fresh();
    }

    public function test_high_confidence_how_to_help_request_is_auto_resolved_with_reply(): void
    {
        $r = $this->rules($this->report());

        $this->assertSame('resolved', $r->status);
        $this->assertSame('guidance', $r->resolution);
        $this->assertSame('Open Leave in the sidebar and press New Application.', $r->action_taken);
        $this->assertNotNull($r->resolved_at);
        $this->assertContains('guidance_sent', $r->events()->pluck('type')->all());
        Mail::assertQueued(ErrorReportStatusMail::class, fn ($m) => $m->event === 'resolved');
    }

    public function test_a_failed_write_in_the_activity_keeps_the_help_request_open_for_a_person(): void
    {
        $failed = [['t' => 'click', 'label' => 'Delete'], ['t' => 'request', 'method' => 'DELETE', 'path' => '/api/v1/x', 'status' => 422]];

        $r = $this->rules($this->report(['activity' => $failed]));

        $this->assertSame('open', $r->status);
        $this->assertNull($r->resolution);
        Mail::assertNotQueued(ErrorReportStatusMail::class);
    }

    public function test_a_failed_read_or_a_successful_write_does_not_block_the_auto_answer(): void
    {
        $ok = [['t' => 'request', 'method' => 'GET', 'path' => '/p', 'status' => 404], ['t' => 'request', 'method' => 'POST', 'path' => '/q', 'status' => 200]];

        $this->assertSame('resolved', $this->rules($this->report(['activity' => $ok]))->status);
    }

    public function test_the_mis_notification_opens_the_reports_own_tab_with_it_searched(): void
    {
        $r = $this->report();
        $mis = User::factory()->create();
        $role = Role::create(['name' => 'MIS '.uniqid()]);
        $role->permissions()->attach(Permission::firstOrCreate(['name' => 'error-reports.manage'], ['module' => 'Errors', 'description' => 'manage']));
        $mis->roles()->attach($role);

        app(ErrorReportService::class)->notifyMis($r->fresh());

        $url = (string) ($mis->notifications()->latest()->first()?->data['url'] ?? '');
        $this->assertStringContainsString('kind=help_request', $url);
        $this->assertStringContainsString('search='.$r->report_no, $url);
    }

    public function test_user_error_and_permission_classifications_also_auto_resolve(): void
    {
        foreach (['user_error', 'permission'] as $class) {
            $r = $this->rules($this->report(['triage' => $this->triage(['classification' => $class])]));
            $this->assertSame('guidance', $r->resolution, $class);
        }
    }

    public function test_the_same_classification_on_a_bug_is_never_auto_resolved(): void
    {
        $r = $this->rules($this->report(['kind' => 'bug', 'evidence_level' => 'client_captured']));

        $this->assertSame('open', $r->status);
        $this->assertNull($r->resolution);
    }

    public function test_medium_confidence_or_an_empty_reply_is_never_auto_resolved(): void
    {
        $this->assertSame('open', $this->rules($this->report(['triage' => $this->triage(['confidence' => 'medium'])]))->status);
        $this->assertSame('open', $this->rules($this->report(['triage' => $this->triage(['reporter_reply' => '  '])]))->status);
        $this->assertSame('open', $this->rules($this->report(['triage' => $this->triage(['classification' => 'bug'])]))->status);
    }

    public function test_severity_sets_priority_and_a_critical_module_gets_a_high_floor_when_server_confirmed(): void
    {
        $plain = $this->rules($this->report(['kind' => 'bug', 'evidence_level' => 'client_captured', 'triage' => $this->triage(['classification' => 'bug', 'severity' => 'low', 'module_key' => 'payroll'])]));
        $floored = $this->rules($this->report(['kind' => 'bug', 'evidence_level' => 'server_confirmed', 'triage' => $this->triage(['classification' => 'bug', 'severity' => 'low', 'module_key' => 'payroll'])]));
        $other = $this->rules($this->report(['kind' => 'bug', 'evidence_level' => 'server_confirmed', 'triage' => $this->triage(['classification' => 'bug', 'severity' => 'low', 'module_key' => 'library'])]));

        $this->assertSame('low', $plain->priority);
        $this->assertSame('high', $floored->priority);
        $this->assertSame('low', $other->priority);
    }

    public function test_five_or_more_affected_users_bump_priority_one_level_capped_at_critical(): void
    {
        $bumped = $this->rules($this->report(['kind' => 'bug', 'affected_count' => 5, 'triage' => $this->triage(['classification' => 'bug', 'severity' => 'medium'])]));
        $capped = $this->rules($this->report(['kind' => 'bug', 'affected_count' => 9, 'triage' => $this->triage(['classification' => 'bug', 'severity' => 'critical'])]));
        $few = $this->rules($this->report(['kind' => 'bug', 'affected_count' => 4, 'triage' => $this->triage(['classification' => 'bug', 'severity' => 'medium'])]));

        $this->assertSame('high', $bumped->priority);
        $this->assertSame('critical', $capped->priority);
        $this->assertSame('medium', $few->priority);
    }

    public function test_priority_is_left_alone_once_mis_has_started_work(): void
    {
        $r = $this->rules($this->report(['kind' => 'bug', 'status' => 'in_progress', 'priority' => 'critical', 'triage' => $this->triage(['classification' => 'bug', 'severity' => 'low'])]));

        $this->assertSame('critical', $r->priority);
    }

    public function test_high_confidence_duplicate_merges_subscribes_and_counts(): void
    {
        $original = $this->report(['kind' => 'bug', 'report_no' => 'ERR-2026-0100', 'affected_count' => 1]);
        $dup = $this->report(['kind' => 'bug', 'triage' => $this->triage(['classification' => 'duplicate', 'duplicate_of' => 'ERR-2026-0100'])]);

        $dup = $this->rules($dup);

        $this->assertSame($original->id, $dup->duplicate_of_id);
        $this->assertSame('resolved', $dup->status);
        $this->assertSame('duplicate', $dup->resolution);
        $this->assertTrue($original->subscribers()->whereKey($dup->user_id)->exists());
        $this->assertSame(2, $original->fresh()->affected_count);
        $this->assertContains('merged', $dup->events()->pluck('type')->all());
    }

    public function test_a_duplicate_pointing_at_nothing_or_itself_or_at_low_confidence_is_ignored(): void
    {
        $self = $this->report(['kind' => 'bug', 'report_no' => 'ERR-2026-0200', 'triage' => $this->triage(['classification' => 'duplicate', 'duplicate_of' => 'ERR-2026-0200'])]);
        $ghost = $this->report(['kind' => 'bug', 'triage' => $this->triage(['classification' => 'duplicate', 'duplicate_of' => 'ERR-2026-9999'])]);
        $this->report(['kind' => 'bug', 'report_no' => 'ERR-2026-0300']);
        $low = $this->report(['kind' => 'bug', 'triage' => $this->triage(['classification' => 'duplicate', 'confidence' => 'medium', 'duplicate_of' => 'ERR-2026-0300'])]);

        foreach ([$self, $ghost, $low] as $r) {
            $r = $this->rules($r);
            $this->assertNull($r->duplicate_of_id);
            $this->assertSame('open', $r->status);
        }
    }

    public function test_resolving_a_report_notifies_its_subscribers_in_app(): void
    {
        $permission = Permission::firstOrCreate(['name' => 'error-reports.manage'], ['module' => 'MIS']);
        $role = Role::firstOrCreate(['name' => 'MIS']);
        $role->permissions()->syncWithoutDetaching($permission);
        $mis = User::factory()->create();
        $mis->roles()->attach($role);
        $r = $this->report(['kind' => 'bug']);
        $follower = User::factory()->create();
        $r->subscribers()->attach($follower->id);

        $this->actingAs($mis)->put(route('error-reports.update', $r), ['status' => 'resolved', 'action_taken' => 'Fixed it.'])->assertRedirect();

        $this->assertSame(1, $follower->notifications()->count());
        $this->assertStringContainsString($r->report_no, json_encode($follower->notifications()->first()->data));
    }

    public function test_store_dispatches_the_triage_job_for_bugs_and_help_requests(): void
    {
        Queue::fake([TriageErrorReportJob::class]);
        $user = User::factory()->create();
        $bug = [['t' => 'request', 'method' => 'POST', 'path' => 'x', 'status' => 500, 'ms' => 1, 'requestId' => null, 'fields' => []]];

        $this->actingAs($user)->postJson(route('error-reports.store'), ['title' => 't', 'description' => 'The leave form did not save for me.', 'kind' => 'bug', 'activity' => $bug])->assertOk();
        $this->actingAs($user)->postJson(route('error-reports.store'), ['title' => 't2', 'description' => 'I do not know how to file a leave.', 'kind' => 'help_request'])->assertOk();

        Queue::assertPushed(TriageErrorReportJob::class, 2);
        Queue::assertPushed(TriageErrorReportJob::class, fn ($j) => $j->reportId === ErrorReport::where('title', 't')->value('id'));
    }

    public function test_a_finished_triage_run_applies_the_rules(): void
    {
        $client = Mockery::mock(BedrockRuntimeClient::class);
        $client->shouldReceive('converse')->once()->andReturn(['output' => ['message' => ['content' => [['toolUse' => ['name' => 'record_error_triage', 'input' => $this->triage()]]]]]]);
        $factory = Mockery::mock(DynaBedrockClientFactory::class);
        $factory->shouldReceive('make')->andReturn($client);
        $this->app->instance(DynaBedrockClientFactory::class, $factory);
        $r = $this->report(['triage' => null, 'triage_status' => null]);

        app(ErrorTriageService::class)->run($r);

        $this->assertSame('guidance', $r->fresh()->resolution);
    }
}

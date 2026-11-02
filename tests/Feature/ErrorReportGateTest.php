<?php

namespace Tests\Feature;

use App\Models\ErrorOccurrence;
use App\Models\ErrorReport;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ErrorReportGateTest extends TestCase
{
    use RefreshDatabase;

    private const DESC = 'I pressed Submit on the leave form and nothing was saved.';

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        // The queue is synchronous under test: never run the real AI triage from a store() call.
        Queue::fake([\App\Jobs\ErrorReports\TriageErrorReportJob::class]);
    }

    private function req(int $status, array $extra = []): array
    {
        return $extra + ['t' => 'request', 'method' => 'POST', 'path' => 'hr/leave', 'status' => $status, 'ms' => 90, 'requestId' => null, 'fields' => []];
    }

    private function occurrence(User $user, string $fp = 'fp-1'): ErrorOccurrence
    {
        return ErrorOccurrence::create([
            'reference' => 'ERR-261102-'.strtoupper(substr(md5(uniqid()), 0, 5)), 'request_id' => 'r-'.uniqid(), 'user_id' => $user->id,
            'status' => 500, 'exception_class' => \RuntimeException::class, 'message' => 'boom', 'frames' => [],
            'route_name' => 'hr.leave.store', 'url_path' => 'hr/leave', 'fingerprint' => sha1($fp), 'created_at' => now()->subMinutes(1),
        ]);
    }

    private function submit(User $u, array $body)
    {
        return $this->actingAs($u)->postJson(route('error-reports.store'), $body + ['title' => 'Leave will not save', 'description' => self::DESC]);
    }

    public function test_bug_without_evidence_is_rejected_and_nothing_is_stored(): void
    {
        $this->submit(User::factory()->create(), ['kind' => 'bug'])->assertStatus(422)->assertJsonStructure(['message']);

        $this->assertDatabaseCount('error_reports', 0);
    }

    public function test_bug_from_a_422_is_rejected_with_the_plain_answer(): void
    {
        $this->submit(User::factory()->create(), ['kind' => 'bug', 'activity' => [$this->req(422, ['fields' => ['start_date']])]])
            ->assertStatus(422)
            ->assertJsonPath('plain_answer.title', 'Please check these fields')
            ->assertJsonPath('kind', 'input_error');

        $this->assertDatabaseCount('error_reports', 0);
    }

    public function test_bug_with_a_server_occurrence_is_stored_server_confirmed_with_timeline(): void
    {
        $user = User::factory()->create();
        $occ = $this->occurrence($user);

        $this->submit($user, ['kind' => 'bug', 'reference' => $occ->reference])->assertOk();

        $r = ErrorReport::firstOrFail();
        $this->assertSame('bug', $r->kind);
        $this->assertSame('server_confirmed', $r->evidence_level);
        $this->assertSame($occ->id, $r->occurrence_id);
        $this->assertSame($occ->fingerprint, $r->fingerprint);
        $this->assertSame(['received', 'verified'], $r->events()->pluck('type')->all());
    }

    public function test_client_captured_bug_is_stored_with_its_activity(): void
    {
        $this->submit(User::factory()->create(), ['kind' => 'bug', 'activity' => [$this->req(503)]])->assertOk();

        $r = ErrorReport::firstOrFail();
        $this->assertSame('client_captured', $r->evidence_level);
        $this->assertSame(503, $r->activity[0]['status']);
    }

    public function test_client_sent_evidence_level_is_ignored(): void
    {
        $user = User::factory()->create();

        $this->submit($user, ['kind' => 'bug', 'evidence_level' => 'server_confirmed'])->assertStatus(422);
        $this->submit($user, ['kind' => 'help_request', 'evidence_level' => 'server_confirmed'])->assertOk();

        $this->assertSame('user_described', ErrorReport::firstOrFail()->evidence_level);
    }

    public function test_help_request_without_evidence_is_allowed(): void
    {
        $this->submit(User::factory()->create(), ['kind' => 'help_request'])->assertOk();

        $this->assertSame('help_request', ErrorReport::firstOrFail()->kind);
    }

    public function test_sixth_help_request_in_a_day_is_rejected(): void
    {
        $user = User::factory()->create();
        for ($i = 0; $i < 5; $i++) {
            $this->submit($user, ['kind' => 'help_request'])->assertOk();
        }

        $this->submit($user, ['kind' => 'help_request'])->assertStatus(422);
        $this->assertSame(5, ErrorReport::count());
    }

    public function test_second_user_with_the_same_fingerprint_attaches_instead_of_creating(): void
    {
        $first = User::factory()->create();
        $second = User::factory()->create();
        $this->submit($first, ['kind' => 'bug', 'reference' => $this->occurrence($first)->reference])->assertOk();
        $occ2 = $this->occurrence($second);

        $this->submit($second, ['kind' => 'bug', 'reference' => $occ2->reference])
            ->assertOk()->assertJsonPath('duplicate', true);

        $this->assertSame(1, ErrorReport::count());
        $r = ErrorReport::first();
        $this->assertSame(2, $r->affected_count);
        $this->assertTrue($r->subscribers()->whereKey($second->id)->exists());
    }

    public function test_me_too_is_idempotent_and_not_for_the_reporter(): void
    {
        $reporter = User::factory()->create();
        $other = User::factory()->create();
        $r = ErrorReport::create(['report_no' => 'ERR-2026-0001', 'user_id' => $reporter->id, 'title' => 't', 'description' => self::DESC,
            'status' => 'open', 'priority' => 'medium', 'fingerprint' => sha1('x')]);

        $this->actingAs($other)->postJson(route('error-reports.me-too', $r))->assertOk();
        $this->actingAs($other)->postJson(route('error-reports.me-too', $r))->assertOk();
        $this->actingAs($reporter)->postJson(route('error-reports.me-too', $r))->assertOk();

        $this->assertSame(2, $r->fresh()->affected_count);
        $this->assertSame(1, $r->subscribers()->count());
    }

    public function test_only_the_reporter_can_reopen_a_guidance_resolution(): void
    {
        $reporter = User::factory()->create();
        $other = User::factory()->create();
        $r = ErrorReport::create(['report_no' => 'ERR-2026-0002', 'user_id' => $reporter->id, 'title' => 't', 'description' => self::DESC,
            'status' => 'resolved', 'priority' => 'medium', 'kind' => 'help_request', 'resolution' => 'guidance', 'resolved_at' => now()]);
        $notGuidance = ErrorReport::create(['report_no' => 'ERR-2026-0003', 'user_id' => $reporter->id, 'title' => 't', 'description' => self::DESC,
            'status' => 'resolved', 'priority' => 'medium', 'resolved_at' => now()]);

        $this->actingAs($other)->postJson(route('error-reports.reopen', $r))->assertForbidden();
        $this->actingAs($reporter)->postJson(route('error-reports.reopen', $notGuidance))->assertStatus(422);
        $this->actingAs($reporter)->postJson(route('error-reports.reopen', $r))->assertOk();

        $r->refresh();
        $this->assertSame('open', $r->status);
        $this->assertNull($r->resolution);
        $this->assertNull($r->resolved_at);
        $this->assertSame(['reopened'], $r->events()->pluck('type')->all());
    }

    public function test_events_are_recorded_on_submit_and_when_mis_resolves(): void
    {
        $permission = Permission::firstOrCreate(['name' => 'error-reports.manage'], ['module' => 'MIS']);
        $role = Role::firstOrCreate(['name' => 'MIS']);
        $role->permissions()->syncWithoutDetaching($permission);
        $mis = User::factory()->create();
        $mis->roles()->attach($role);
        $user = User::factory()->create();
        $this->submit($user, ['kind' => 'bug', 'activity' => [$this->req(500)]])->assertOk();
        $r = ErrorReport::firstOrFail();

        $this->actingAs($mis)->put(route('error-reports.update', $r), ['status' => 'in_progress'])->assertRedirect();
        $this->actingAs($mis)->put(route('error-reports.update', $r), ['status' => 'resolved', 'action_taken' => 'Fixed.'])->assertRedirect();

        $this->assertSame(['received', 'in_progress', 'resolved'], $r->events()->pluck('type')->all());
    }

    public function test_stored_activity_keeps_only_known_keys_and_is_truncated(): void
    {
        $user = User::factory()->create();
        $activity = [
            $this->req(500, ['evil' => str_repeat('x', 50000), 'path' => str_repeat('p', 900), 'fields' => array_merge(array_fill(0, 40, 'field'), [['not' => 'a string']])]),
            ['t' => 'js_error', 'message' => str_repeat('m', 5000), 'stack' => 'secret stack'],
            ['t' => 'click', 'label' => str_repeat('l', 500), 'html' => '<script>alert(1)</script>'],
            ['t' => 'not-a-real-type', 'message' => 'ignored'],
            'not even an array',
        ];

        $this->submit($user, ['kind' => 'bug', 'activity' => array_slice($activity, 0, 4)])->assertOk();

        $stored = ErrorReport::firstOrFail()->activity;
        $this->assertCount(3, $stored, 'unknown event types are dropped');
        $this->assertArrayNotHasKey('evil', $stored[0]);
        $this->assertSame(300, mb_strlen($stored[0]['path']));
        $this->assertCount(20, $stored[0]['fields']);
        $this->assertSame(200, mb_strlen($stored[1]['message']));
        $this->assertArrayNotHasKey('stack', $stored[1]);
        $this->assertSame(60, mb_strlen($stored[2]['label']));
        $this->assertArrayNotHasKey('html', $stored[2]);
        $this->assertLessThan(5000, strlen(json_encode($stored)));
    }
}

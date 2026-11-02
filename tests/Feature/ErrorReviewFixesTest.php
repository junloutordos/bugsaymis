<?php

namespace Tests\Feature;

use App\Jobs\ErrorReports\TriageErrorReportJob;
use App\Models\ErrorOccurrence;
use App\Models\ErrorReport;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\ErrorReports\ActivitySanitizer;
use App\Services\ErrorReports\ErrorEvidenceService;
use App\Services\ErrorReports\ErrorOccurrenceRecorder;
use App\Services\ErrorReportService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** Fixes found by the whole-branch review of the guided error reporting work. */
class ErrorReviewFixesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Queue::fake([TriageErrorReportJob::class]);
    }

    private function triage(array $over = []): array
    {
        return $over + [
            'classification' => 'how_to', 'confidence' => 'high', 'module_key' => 'leave', 'severity' => 'medium', 'severity_reason' => '',
            'summary' => 's', 'root_cause' => '', 'suspected_files' => [], 'suggested_fix' => '', 'plan' => [], 'test_to_add' => '',
            'reporter_reply' => 'Open Leave in the sidebar and press New Application.', 'questions' => [], 'duplicate_of' => null,
        ];
    }

    private function report(array $o = []): ErrorReport
    {
        return ErrorReport::create($o + [
            'report_no' => 'ERR-2026-'.str_pad((string) (ErrorReport::count() + 1), 4, '0', STR_PAD_LEFT),
            'user_id' => User::factory()->create(['email' => 'u'.uniqid().'@example.com'])->id, 'title' => 'Leave will not save',
            'description' => 'I pressed Submit on the leave form and nothing was saved.', 'status' => 'open', 'priority' => 'medium',
            'kind' => 'bug', 'evidence_level' => 'client_captured', 'triage' => $this->triage(['classification' => 'bug']), 'triage_status' => 'done',
        ]);
    }

    private function rules(ErrorReport $r): ErrorReport
    {
        app(ErrorReportService::class)->applyTriageRules($r->fresh());

        return $r->fresh();
    }

    private function occurrence(User $user, string $fp = 'fp-1'): ErrorOccurrence
    {
        return ErrorOccurrence::create([
            'reference' => 'ERR-261102-'.strtoupper(substr(md5(uniqid()), 0, 5)), 'request_id' => 'r-'.uniqid(), 'user_id' => $user->id,
            'status' => 500, 'exception_class' => \RuntimeException::class, 'message' => 'boom', 'frames' => [],
            'route_name' => 'hr.leave.store', 'url_path' => 'hr/leave', 'fingerprint' => sha1($fp), 'created_at' => now()->subMinute(),
        ]);
    }

    private function submit(User $u, array $body)
    {
        return $this->actingAs($u)->postJson(route('error-reports.store'), $body + ['title' => 'Leave will not save', 'description' => 'I pressed Submit on the leave form and nothing was saved.']);
    }

    private function fiveHundred(): array
    {
        return [['t' => 'request', 'method' => 'POST', 'path' => 'hr/leave', 'status' => 500, 'ms' => 5, 'requestId' => null, 'fields' => []]];
    }

    // ── #2 never overwrite work MIS already started ──────────────────────────
    public function test_a_duplicate_verdict_never_overwrites_a_report_mis_already_picked_up(): void
    {
        $this->report(['report_no' => 'ERR-2026-0100']);
        $r = $this->rules($this->report(['status' => 'in_progress', 'action_taken' => 'MIS note', 'triage' => $this->triage(['classification' => 'duplicate', 'duplicate_of' => 'ERR-2026-0100'])]));

        $this->assertSame('in_progress', $r->status);
        $this->assertSame('MIS note', $r->action_taken);
        $this->assertNull($r->duplicate_of_id);
    }

    public function test_guidance_never_overwrites_a_report_mis_already_picked_up(): void
    {
        $r = $this->rules($this->report(['kind' => 'help_request', 'status' => 'in_progress', 'action_taken' => 'MIS note', 'triage' => $this->triage()]));

        $this->assertSame('in_progress', $r->status);
        $this->assertSame('MIS note', $r->action_taken);
        $this->assertNull($r->resolution);
    }

    // ── #3 the model may only merge into a related, same-kind report ─────────
    public function test_a_duplicate_verdict_must_point_at_a_related_report(): void
    {
        $this->report(['report_no' => 'ERR-2026-0100', 'title' => 'Unrelated grade problem']);
        $r = $this->rules($this->report(['triage' => $this->triage(['classification' => 'duplicate', 'duplicate_of' => 'ERR-2026-0100'])]));

        $this->assertNull($r->duplicate_of_id);
        $this->assertSame('open', $r->status);
    }

    public function test_a_shared_fingerprint_or_title_counts_as_related_but_the_kind_must_match(): void
    {
        $byFp = $this->report(['report_no' => 'ERR-2026-0100', 'title' => 'Something else', 'fingerprint' => sha1('same')]);
        $merged = $this->rules($this->report(['fingerprint' => sha1('same'), 'triage' => $this->triage(['classification' => 'duplicate', 'duplicate_of' => 'ERR-2026-0100'])]));
        $this->assertSame($byFp->id, $merged->duplicate_of_id);

        $this->report(['report_no' => 'ERR-2026-0200']);
        $help = $this->rules($this->report(['kind' => 'help_request', 'triage' => $this->triage(['classification' => 'duplicate', 'duplicate_of' => 'ERR-2026-0200'])]));
        $this->assertNull($help->duplicate_of_id);
    }

    // ── #4 abuse limits ──────────────────────────────────────────────────────
    public function test_store_and_the_join_endpoints_are_throttled(): void
    {
        foreach (['error-reports.store', 'error-reports.evaluate', 'error-reports.me-too', 'error-reports.reopen'] as $name) {
            $this->assertContains('throttle:30,1', Route::getRoutes()->getByName($name)->gatherMiddleware(), $name);
        }
    }

    public function test_a_user_cannot_file_more_than_20_bug_reports_a_day(): void
    {
        $user = User::factory()->create();
        for ($i = 0; $i < 20; $i++) {
            $this->report(['user_id' => $user->id, 'report_no' => 'ERR-2026-'.(5000 + $i), 'fingerprint' => sha1("f$i")]);
        }

        $this->submit($user, ['kind' => 'bug', 'activity' => $this->fiveHundred()])->assertStatus(422)->assertJsonStructure(['message']);
        $this->assertSame(20, ErrorReport::count());
    }

    // ── #5 a different problem is not swallowed ──────────────────────────────
    public function test_distinct_files_a_new_report_even_when_one_is_open(): void
    {
        $first = User::factory()->create();
        $second = User::factory()->create();
        $this->submit($first, ['kind' => 'bug', 'reference' => $this->occurrence($first)->reference])->assertOk();

        $this->submit($second, ['kind' => 'bug', 'distinct' => true, 'reference' => $this->occurrence($second)->reference])->assertOk()->assertJsonMissing(['duplicate' => true]);

        $this->assertSame(2, ErrorReport::count());
    }

    public function test_joining_an_open_report_keeps_what_the_user_wrote(): void
    {
        $first = User::factory()->create();
        $second = User::factory()->create();
        $this->submit($first, ['kind' => 'bug', 'reference' => $this->occurrence($first)->reference])->assertOk();

        $this->submit($second, ['kind' => 'bug', 'description' => 'Mine happened while I was printing my payslip.', 'reference' => $this->occurrence($second)->reference])
            ->assertOk()->assertJsonPath('duplicate', true);

        $event = ErrorReport::first()->events()->where('type', 'me_too')->first();
        $this->assertNotNull($event);
        $this->assertStringContainsString('printing my payslip', $event->body);
    }

    // ── #6 auto-sent replies are filtered; real faults are never auto-closed ──
    public function test_a_reply_that_leaks_technical_detail_is_not_auto_sent(): void
    {
        foreach (['See app/Http/Controllers/X.php line 3.', 'The SQL query failed.', 'A RuntimeException was thrown.', 'Related ERR-2026-0001 explains it.', 'Check foo.php please.'] as $reply) {
            $r = $this->rules($this->report(['kind' => 'help_request', 'triage' => $this->triage(['reporter_reply' => $reply])]));
            $this->assertSame('open', $r->status, $reply);
        }
    }

    public function test_a_help_request_with_a_real_server_fault_is_never_auto_closed(): void
    {
        $user = User::factory()->create();
        $occ = $this->occurrence($user);

        $r = $this->rules($this->report(['user_id' => $user->id, 'kind' => 'help_request', 'evidence_level' => 'server_confirmed', 'occurrence_id' => $occ->id, 'triage' => $this->triage()]));

        $this->assertSame('open', $r->status);
    }

    // ── #7 priority rules really run ─────────────────────────────────────────
    public function test_me_too_that_reaches_five_affected_raises_priority(): void
    {
        $r = $this->report(['affected_count' => 4, 'triage' => $this->triage(['classification' => 'bug', 'severity' => 'medium'])]);

        $this->actingAs(User::factory()->create())->postJson(route('error-reports.me-too', $r))->assertOk();

        $r->refresh();
        $this->assertSame(5, $r->affected_count);
        $this->assertSame('high', $r->priority);
    }

    public function test_a_priority_chosen_by_mis_is_not_overwritten_by_a_late_triage(): void
    {
        $permission = Permission::firstOrCreate(['name' => 'error-reports.manage'], ['module' => 'MIS']);
        $role = Role::firstOrCreate(['name' => 'MIS']);
        $role->permissions()->syncWithoutDetaching($permission);
        $mis = User::factory()->create();
        $mis->roles()->attach($role);
        $r = $this->report(['triage' => null, 'triage_status' => 'running']);

        $this->actingAs($mis)->put(route('error-reports.update', $r), ['priority' => 'low'])->assertRedirect();
        $r->update(['triage' => $this->triage(['classification' => 'bug', 'severity' => 'critical']), 'triage_status' => 'done']);

        $this->assertSame('low', $this->rules($r)->priority);
    }

    // ── #8 stale or benign client evidence ───────────────────────────────────
    public function test_stale_client_events_are_ignored_but_fresh_or_untimed_ones_count(): void
    {
        $user = User::factory()->create();
        $svc = app(ErrorEvidenceService::class);
        $stale = now()->subMinutes(30)->getTimestampMs();
        $fresh = now()->subMinute()->getTimestampMs();

        $this->assertSame('user_described', $svc->evaluate($user, [['t' => 'js_error', 'message' => 'x', 'at' => $stale]], null)['level']);
        $this->assertSame('client_captured', $svc->evaluate($user, [['t' => 'js_error', 'message' => 'x', 'at' => $fresh]], null)['level']);
        $this->assertSame('client_captured', $svc->evaluate($user, [['t' => 'js_error', 'message' => 'x']], null)['level']);
    }

    public function test_the_sanitizer_keeps_the_timestamp_as_an_integer(): void
    {
        $clean = app(ActivitySanitizer::class)->clean([['t' => 'click', 'label' => 'a', 'at' => '1700000000000']]);

        $this->assertSame(1700000000000, $clean[0]['at']);
    }

    // ── #9 no SQL or bound values in what we store or send ───────────────────
    public function test_sql_and_bound_values_are_stripped_from_recorded_messages(): void
    {
        $e = new QueryException('mysql', 'select * from users where email = ?', ['juan@example.com'], new \PDOException('SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry'));

        $safe = ErrorOccurrenceRecorder::safeMessage($e);

        $this->assertStringContainsString('SQLSTATE[23000]', $safe);
        $this->assertStringNotContainsString('juan@example.com', $safe);
        $this->assertStringNotContainsString('select', strtolower($safe));
        $dup = new QueryException('mysql', 'insert into users (email) values (?)', ['ana@example.com'], new \PDOException("SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry 'ana@example.com' for key 'users_email_unique'"));
        $this->assertStringNotContainsString('ana@example.com', ErrorOccurrenceRecorder::safeMessage($dup));
        $this->assertSame('plain message', ErrorOccurrenceRecorder::safeMessage(new \RuntimeException('plain message')));
    }

    // ── privacy: the page URL never carries query values ─────────────────────
    public function test_page_url_query_values_are_not_stored(): void
    {
        $this->submit(User::factory()->create(), ['kind' => 'bug', 'activity' => $this->fiveHundred(), 'page_url' => 'https://mis.crc.pshs.edu.ph/hr/leave?token=abc&name=Juan#top']);

        $this->assertSame('https://mis.crc.pshs.edu.ph/hr/leave', ErrorReport::firstOrFail()->page_url);
    }
}

<?php

namespace Tests\Feature;

use App\Mail\ErrorReportResolvedDigestMail;
use App\Mail\ErrorReportStatusMail;
use App\Models\ErrorReport;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** The reporter hears about their report: received, in progress, resolved, reopened (in-app + email), and MIS notes (in-app). */
class ErrorReportReporterNotificationTest extends TestCase
{
    use RefreshDatabase;

    private User $mis;

    private User $reporter;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        // The queue is synchronous under test: never run the real AI triage from a store() call.
        Queue::fake([\App\Jobs\ErrorReports\TriageErrorReportJob::class]);
        $permission = Permission::firstOrCreate(['name' => 'error-reports.manage'], ['module' => 'MIS']);
        $role = Role::firstOrCreate(['name' => 'MIS']);
        $role->permissions()->syncWithoutDetaching($permission);
        $this->mis = User::factory()->create();
        $this->mis->roles()->attach($role);
        $this->reporter = User::factory()->create(['email' => 'reporter@example.com']);
    }

    private function report(array $o = []): ErrorReport
    {
        return ErrorReport::create($o + [
            'report_no' => 'ERR-2026-'.str_pad((string) (ErrorReport::count() + 1), 4, '0', STR_PAD_LEFT),
            'user_id' => $this->reporter->id, 'title' => 'Save fails', 'description' => 'Clicking Save does nothing at all.',
            'status' => 'open', 'priority' => 'medium',
        ]);
    }

    private function update(ErrorReport $r, array $data)
    {
        return $this->actingAs($this->mis)->put(route('error-reports.update', $r), $data)->assertRedirect();
    }

    private function bell(): int
    {
        return $this->reporter->notifications()->count();
    }

    public function test_submitting_a_report_acknowledges_the_reporter(): void
    {
        $this->actingAs($this->reporter)->postJson(route('error-reports.store'), [
            'title' => 'Save fails', 'description' => 'Clicking Save on the leave form does nothing.',
            'activity' => [['t' => 'request', 'method' => 'POST', 'path' => 'hr/leave', 'status' => 500, 'ms' => 50, 'requestId' => null, 'fields' => []]],
        ])->assertOk();

        $this->assertSame(1, $this->bell());
        $this->assertSame('Received', $this->reporter->notifications()->first()->data['status']);
        Mail::assertQueued(ErrorReportStatusMail::class, fn ($m) => $m->event === 'submitted' && $m->hasTo('reporter@example.com'));
    }

    public function test_in_progress_resolved_and_reopened_each_notify_and_email_once(): void
    {
        $r = $this->report();

        $this->update($r, ['status' => 'in_progress']);
        $this->update($r, ['status' => 'resolved', 'action_taken' => 'Fixed the save handler.']);
        $this->update($r, ['status' => 'open']);

        $this->assertSame(3, $this->bell());
        $statuses = $this->reporter->notifications()->get()->pluck('data.status')->sort()->values()->all();
        $this->assertSame(['In progress', 'Reopened', 'Resolved'], $statuses);
        foreach (['in_progress', 'resolved', 'reopened'] as $event) {
            Mail::assertQueued(ErrorReportStatusMail::class, fn ($m) => $m->event === $event);
        }
        $this->assertNotNull($r->fresh()->reporter_notified_at);
    }

    public function test_the_resolved_message_carries_the_mis_note(): void
    {
        $r = $this->report();

        $this->update($r, ['status' => 'resolved', 'action_taken' => 'Fixed the save handler.']);

        $this->assertSame('Fixed the save handler.', $this->reporter->notifications()->first()->data['remarks']);
        Mail::assertQueued(ErrorReportStatusMail::class, fn ($m) => $m->event === 'resolved' && $m->report->action_taken === 'Fixed the save handler.');
    }

    public function test_the_email_renders_for_every_event(): void
    {
        $r = $this->report(['status' => 'resolved', 'resolved_at' => now(), 'action_taken' => 'Fixed the save handler.']);

        foreach (['submitted', 'in_progress', 'resolved', 'reopened'] as $event) {
            $html = (new ErrorReportStatusMail($r->load('reporter'), $event))->render();
            $this->assertStringContainsString($r->report_no, $html);
            $this->assertStringContainsString('Fixed the save handler.', $html);
        }
    }

    public function test_a_note_edit_alone_notifies_in_app_without_email(): void
    {
        $r = $this->report(['status' => 'in_progress']);

        $this->update($r, ['action_taken' => 'Looking at the server log.']);

        $this->assertSame(1, $this->bell());
        Mail::assertNothingQueued();
    }

    public function test_priority_assignee_or_an_unchanged_save_send_nothing(): void
    {
        $r = $this->report(['status' => 'in_progress', 'action_taken' => 'Looking.']);

        $this->update($r, ['priority' => 'high', 'assigned_to' => $this->mis->id]);
        $this->update($r, ['status' => 'in_progress', 'action_taken' => 'Looking.']);

        $this->assertSame(0, $this->bell());
        Mail::assertNothingQueued();
    }

    public function test_an_inactive_reporter_is_skipped(): void
    {
        $this->reporter->update(['status' => 'inactive']);
        $r = $this->report();

        $this->update($r, ['status' => 'resolved']);

        $this->assertSame(0, $this->bell());
        Mail::assertNothingQueued();
    }

    public function test_a_mail_failure_does_not_break_the_update(): void
    {
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('smtp down'));
        $r = $this->report();

        $this->update($r, ['status' => 'resolved']);

        $this->assertSame('resolved', $r->fresh()->status);
        $this->assertSame(1, $this->bell(), 'the in-app notice still went out');
    }

    public function test_the_one_off_command_sends_one_digest_per_reporter_then_nothing(): void
    {
        $other = User::factory()->create(['email' => 'other@example.com']);
        $a1 = $this->report(['status' => 'resolved', 'resolved_at' => now()->subMonth(), 'action_taken' => 'Fixed.']);
        $a2 = $this->report(['status' => 'resolved', 'resolved_at' => now()->subDays(3)]);
        $b1 = $this->report(['status' => 'resolved', 'resolved_at' => now()->subDays(9), 'user_id' => $other->id]);
        $done = $this->report(['status' => 'resolved', 'resolved_at' => now(), 'reporter_notified_at' => now()]);
        $open = $this->report();

        $this->artisan('error-reports:notify-resolved')->assertSuccessful();
        $this->assertSame(0, $this->bell());
        Mail::assertNothingQueued();

        $this->artisan('error-reports:notify-resolved', ['--apply' => true])->assertSuccessful();
        $this->assertSame(1, $this->bell(), 'two reports, one bell');
        $this->assertSame(1, $other->notifications()->count());
        Mail::assertQueued(ErrorReportResolvedDigestMail::class, 2);
        Mail::assertQueued(ErrorReportResolvedDigestMail::class, fn ($m) => $m->hasTo('reporter@example.com') && $m->reports->count() === 2);
        foreach ([$a1, $a2, $b1] as $r) {
            $this->assertNotNull($r->fresh()->reporter_notified_at);
        }
        $this->assertNull($open->fresh()->reporter_notified_at);

        $this->artisan('error-reports:notify-resolved', ['--apply' => true])->assertSuccessful();
        $this->assertSame(1, $this->bell(), 'a second run sends nothing more');
        Mail::assertQueued(ErrorReportResolvedDigestMail::class, 2);
    }

    public function test_the_digest_skips_unreachable_reporters_and_leaves_their_reports_unmarked(): void
    {
        $gone = User::factory()->create(['status' => 'inactive', 'email' => 'gone@example.com']);
        $noMail = User::factory()->create(['email' => '']);
        $r1 = $this->report(['status' => 'resolved', 'resolved_at' => now(), 'user_id' => $gone->id]);
        $r2 = $this->report(['status' => 'resolved', 'resolved_at' => now(), 'user_id' => $noMail->id]);

        $this->artisan('error-reports:notify-resolved', ['--apply' => true])->assertSuccessful();

        Mail::assertNothingQueued();
        $this->assertNull($r1->fresh()->reporter_notified_at);
        $this->assertNull($r2->fresh()->reporter_notified_at);
    }

    public function test_the_digest_email_renders_with_notes_for_one_or_many_reports(): void
    {
        $a = $this->report(['status' => 'resolved', 'resolved_at' => now(), 'action_taken' => 'Fixed the save handler.']);
        $b = $this->report(['status' => 'resolved', 'resolved_at' => now()]);

        $many = (new ErrorReportResolvedDigestMail($this->reporter, collect([$a, $b])))->render();
        $one = (new ErrorReportResolvedDigestMail($this->reporter, collect([$a])))->render();

        $this->assertStringContainsString($a->report_no, $many);
        $this->assertStringContainsString($b->report_no, $many);
        $this->assertStringContainsString('Fixed the save handler.', $one);
        $this->assertStringContainsString('2 error reports', $many);
    }
}

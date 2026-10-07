<?php

namespace Tests\Feature\TeacherEvaluation;

use App\Models\AuditLog;
use App\Models\TeacherEvaluation\Conference;
use App\Models\TeacherEvaluation\ImprovementPlan;
use App\Models\TeacherEvaluation\Result;
use App\Services\TeacherEvaluation\ReminderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\Support\CreatesReportViewers;
use Tests\Support\CreatesTeacherEvaluationFixtures;
use Tests\TestCase;

class FollowUpEndpointsTest extends TestCase
{
    use RefreshDatabase, CreatesTeacherEvaluationFixtures, CreatesReportViewers;

    private $period;
    private $ganzon;
    private $abando;
    private $auh;
    private $chief;
    private $hr;
    private $nobody;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Storage::fake('s3');
        [$this->period, [$this->ganzon, $this->abando], $this->auh] = $this->releasedTeachers(['Mary Ann Ganzon', 'Darrell Abando']);
        $this->chief = $this->userWithRole('CID Chief', ['cid.teacher-eval.manage']);
        $this->hr = $this->userWithRole('HR', ['cid.teacher-eval.view-filing']);
        $this->nobody = $this->userWithRole('Faculty');
    }

    private function url(string $name, array $extra = []): string
    {
        return route("cid.teacher-evaluations.$name", array_merge([$this->period], $extra));
    }

    public function test_board_lists_teachers_lowest_gwa_first_and_flags_a_stale_reminder_heartbeat(): void
    {
        Result::where('teacher_id', $this->abando->id)->update(['gwa' => 3.0]);

        $response = $this->actingAs($this->chief)->getJson($this->url('followup'))->assertOk();

        $response->assertJsonPath('rows.0.teacher', 'Darrell Abando')
            ->assertJsonPath('rows.0.gwa', 3)
            ->assertJsonPath('rows.0.conference.status', 'to_schedule')
            ->assertJsonPath('rows.0.plan.status', 'draft')
            ->assertJsonPath('rows.1.teacher', 'Mary Ann Ganzon')
            ->assertJsonPath('reminders.stale', true)
            ->assertJsonPath('reminders.last_ran_at', null);

        app(ReminderService::class)->run();
        $this->actingAs($this->chief)->getJson($this->url('followup'))->assertJsonPath('reminders.stale', false);
    }

    public function test_board_counts_plan_actions_and_overdue_ones(): void
    {
        $plan = ImprovementPlan::where('teacher_id', $this->ganzon->id)->first();
        $plan->update(['status' => 'approved']);
        $plan->actions()->create(['focus' => 'a', 'action' => 'x', 'due_date' => now()->subDays(2)->toDateString(), 'status' => 'pending']);
        $plan->actions()->create(['focus' => 'b', 'action' => 'y', 'due_date' => now()->addDays(9)->toDateString(), 'status' => 'pending']);
        $plan->actions()->create(['focus' => 'c', 'action' => 'z', 'status' => 'done']);

        $row = collect($this->actingAs($this->chief)->getJson($this->url('followup'))->json('rows'))->firstWhere('teacher', 'Mary Ann Ganzon');

        $this->assertSame(3, $row['plan']['actions_total']);
        $this->assertSame(1, $row['plan']['actions_done']);
        $this->assertSame(1, $row['plan']['actions_overdue']);
    }

    public function test_board_and_detail_require_the_manage_permission(): void
    {
        foreach ([$this->nobody, $this->hr, $this->auh, $this->ganzon] as $user) {
            $this->actingAs($user)->getJson($this->url('followup'))->assertForbidden();
            $this->actingAs($user)->getJson($this->url('followup.detail', [$this->ganzon]))->assertForbidden();
        }
    }

    public function test_detail_includes_notes_for_the_cid_and_audits_the_view(): void
    {
        Conference::where('teacher_id', $this->ganzon->id)->update([
            'status' => 'held', 'held_at' => now(), 'notes' => 'Frank discussion', 'teacher_comment' => 'Thanks', 'teacher_ack_at' => now(),
        ]);

        $this->actingAs($this->chief)->getJson($this->url('followup.detail', [$this->ganzon]))
            ->assertOk()
            ->assertJsonPath('conference.notes', 'Frank discussion')
            ->assertJsonPath('conference.teacher_comment', 'Thanks')
            ->assertJsonPath('plan.status', 'draft')
            ->assertJsonStructure(['suggestions']);

        $this->assertSame(1, AuditLog::where('action', 'teacher_eval.conference.notes_view')->count());
    }

    public function test_detail_is_404_for_someone_without_results(): void
    {
        $this->actingAs($this->chief)->getJson($this->url('followup.detail', [$this->nobody]))->assertNotFound();
    }

    public function test_schedule_record_and_cancel_a_conference(): void
    {
        $conference = Conference::where('teacher_id', $this->ganzon->id)->first();
        $this->actingAs($this->chief);

        $this->postJson($this->url('conferences.record', [$conference]), ['notes' => 'too early'])->assertStatus(422);
        $this->postJson($this->url('conferences.schedule', [$conference]), [])->assertStatus(422); // scheduled_at required

        $this->postJson($this->url('conferences.schedule', [$conference]), ['scheduled_at' => '2026-10-20 09:00', 'venue' => 'CID Office'])->assertOk();
        $this->assertSame('scheduled', $conference->fresh()->status);

        $this->postJson($this->url('conferences.record', [$conference]), ['notes' => 'Discussed pacing', 'held_at' => '2026-10-20 10:00'])->assertOk();
        $this->assertSame('held', $conference->fresh()->status);

        $this->postJson($this->url('conferences.cancel', [$conference]))->assertStatus(422); // held cannot be cancelled
    }

    public function test_a_conference_of_another_period_is_not_reachable_through_this_one(): void
    {
        $other = $this->period();
        $foreign = Conference::create(['period_id' => $other->id, 'teacher_id' => $this->abando->id, 'status' => 'to_schedule']);

        $this->actingAs($this->chief)
            ->postJson($this->url('conferences.schedule', [$foreign]), ['scheduled_at' => '2026-10-20 09:00'])
            ->assertNotFound();
    }

    public function test_chief_approves_and_returns_plans_through_the_endpoints(): void
    {
        $plan = ImprovementPlan::where('teacher_id', $this->ganzon->id)->first();
        $this->actingAs($this->chief);

        $this->postJson($this->url('plans.approve', [$plan]))->assertStatus(422); // still a draft

        $plan->update(['status' => 'awaiting_chief']);
        $this->postJson($this->url('plans.return', [$plan]), [])->assertStatus(422); // note required
        $this->postJson($this->url('plans.return', [$plan]), ['note' => 'Add measurable targets'])->assertOk();
        $this->assertSame('draft', $plan->fresh()->status);

        $plan->refresh()->update(['status' => 'awaiting_chief']); // refresh: the controller changed the row behind this instance
        $this->postJson($this->url('plans.approve', [$plan]))->assertOk();
        $this->assertSame('approved', $plan->fresh()->status);
    }

    public function test_an_auh_cannot_approve_even_with_the_plan_permission(): void
    {
        $plan = ImprovementPlan::where('teacher_id', $this->ganzon->id)->first();
        $plan->update(['status' => 'awaiting_chief']);

        $this->actingAs($this->auh)->postJson($this->url('plans.approve', [$plan]))->assertForbidden(); // manage route
        $this->assertSame('awaiting_chief', $plan->fresh()->status);
    }

    public function test_a_chief_approving_their_own_plan_is_refused_by_the_service(): void
    {
        $plan = ImprovementPlan::where('teacher_id', $this->abando->id)->first();
        $plan->update(['teacher_id' => $this->chief->id, 'status' => 'awaiting_chief']);

        $this->actingAs($this->chief)->postJson($this->url('plans.approve', [$plan]))->assertForbidden();
    }

    public function test_filing_flow_checklist_force_packet_and_scan(): void
    {
        $secretary = $this->userWithRole('CID Secretary', ['cid.teacher-eval.manage']);

        $this->actingAs($this->hr)->getJson($this->url('filing.packet'))->assertNotFound(); // nothing filed yet

        $this->actingAs($secretary)->getJson($this->url('filing'))
            ->assertOk()->assertJsonPath('checklist.incomplete', 2)->assertJsonPath('filing', null);

        $this->actingAs($secretary)->postJson($this->url('filing.file'))
            ->assertStatus(422)->assertJsonPath('incomplete', 2);

        $this->actingAs($secretary)->postJson($this->url('filing.file'), ['force' => true])
            ->assertOk()->assertJsonPath('filing.version', 1)->assertJsonPath('filing.hr_recipient_count', 1)->assertJsonPath('filing.incomplete_count', 2);

        // HR may read the packet but cannot file; others cannot read it.
        $this->actingAs($this->hr)->get($this->url('filing.packet'))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->actingAs($this->hr)->postJson($this->url('filing.file'), ['force' => true])->assertForbidden();
        $this->actingAs($this->nobody)->get($this->url('filing.packet'))->assertForbidden();
        $this->actingAs($this->ganzon)->get($this->url('filing.packet'))->assertForbidden();

        $png = 'data:image/png;base64,'.base64_encode("\x89PNG\r\n\x1a\nfake");
        $this->actingAs($secretary)->postJson($this->url('filing.scan'), ['file' => $png])->assertOk()->assertJsonPath('filing.has_scan', true);
        $this->actingAs($this->hr)->get($this->url('filing.scan.download'))->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->actingAs($secretary)->postJson($this->url('filing.scan'), ['file' => 'data:text/html;base64,PGI+'])->assertStatus(422);
    }

    public function test_filed_records_register_is_open_to_hr_and_cid_but_not_others(): void
    {
        $secretary = $this->userWithRole('CID Secretary', ['cid.teacher-eval.manage']);
        $this->actingAs($secretary)->postJson($this->url('filing.file'), ['force' => true])->assertOk();

        $this->actingAs($this->hr)->get(route('cid.teacher-evaluations.filed'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('CID/TeacherEvaluation/FiledRecords')
                ->has('filings', 1)
                ->where('filings.0.period_id', $this->period->id)
                ->where('filings.0.version', 1)
                ->where('filings.0.has_scan', false));
        $this->actingAs($this->chief)->get(route('cid.teacher-evaluations.filed'))->assertOk();
        $this->actingAs($this->nobody)->get(route('cid.teacher-evaluations.filed'))->assertForbidden();
        $this->actingAs($this->auh)->get(route('cid.teacher-evaluations.filed'))->assertForbidden();
    }

    public function test_scan_upload_needs_a_filing_first(): void
    {
        $secretary = $this->userWithRole('CID Secretary', ['cid.teacher-eval.manage']);

        $this->actingAs($secretary)->postJson($this->url('filing.scan'), ['file' => 'data:image/png;base64,AAAA'])->assertStatus(422);
    }
}

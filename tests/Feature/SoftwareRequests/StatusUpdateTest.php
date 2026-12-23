<?php

namespace Tests\Feature\SoftwareRequests;

use App\Mail\SoftwareRequestDecisionMail;
use App\Models\Role;
use App\Models\SoftwareRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** Administrator status updates on already-decided software requests. */
class StatusUpdateTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $u = User::factory()->create(['account_type' => 'employee']);
        $u->roles()->attach(Role::firstOrCreate(['name' => 'Administrator']));

        return $u;
    }

    private function make(string $status): SoftwareRequest
    {
        return SoftwareRequest::create([
            'request_no' => 'SWR-2026-0001', 'user_id' => User::factory()->create(['account_type' => 'employee', 'email' => uniqid('req').'@example.test'])->id,
            'type' => 'modification', 'title' => 'Compliance remark', 'description' => 'Change the threshold.',
            'status' => $status, 'triage_status' => 'done', 'triage' => ['summary' => 's', 'risks' => []],
            'plan_md' => '1. Do it',
        ]);
    }

    private function move(SoftwareRequest $r, string $to, ?string $note = null)
    {
        return $this->postJson(route('software-requests.manage.status', $r), ['status' => $to, 'note' => $note]);
    }

    public static function allowedMoves(): array
    {
        return [
            'approved → in_development'  => ['approved', 'in_development', null],
            'approved → deferred'        => ['approved', 'deferred', 'Later'],
            'approved → declined'        => ['approved', 'declined', 'No'],
            'in_development → released'  => ['in_development', 'released', null],
            'in_development → approved'  => ['in_development', 'approved', 'Paused'],
            'in_development → deferred'  => ['in_development', 'deferred', 'Later'],
            'released → in_development'  => ['released', 'in_development', 'Defect found'],
            'declined → submitted'       => ['declined', 'submitted', 'Reconsidered'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('allowedMoves')]
    public function test_allowed_moves_succeed_and_are_recorded(string $from, string $to, ?string $note): void
    {
        Mail::fake();
        $admin = $this->admin();
        $r = $this->make($from);

        $this->actingAs($admin);
        $this->move($r, $to, $note)->assertOk()->assertJson(['status' => $to]);

        $r->refresh();
        $this->assertSame($to, $r->status);
        $event = $r->events->last();
        $this->assertSame('status_changed', $event->type);
        $this->assertEquals(['from' => $from, 'to' => $to], $event->meta);   // MySQL JSON reorders keys
        $this->assertSame($admin->id, $event->user_id);
    }

    public function test_requester_is_notified_except_when_sent_back_to_approved(): void
    {
        Mail::fake();
        $this->actingAs($this->admin());

        $this->move($this->make('approved'), 'in_development')->assertOk();
        Mail::assertQueued(SoftwareRequestDecisionMail::class, fn ($m) => $m->label === 'In development');

        Mail::fake();
        $r = SoftwareRequest::first();
        $this->move($r, 'approved', 'Paused')->assertOk();
        Mail::assertNothingQueued();
    }

    public function test_released_note_is_kept_for_the_requester_and_agent_note(): void
    {
        Mail::fake();
        $this->actingAs($this->admin());
        $r = $this->make('in_development');

        $this->move($r, 'released', 'Live on production')->assertOk();

        $this->assertSame('Live on production', $r->fresh()->agent_note);
        Mail::assertQueued(SoftwareRequestDecisionMail::class, fn ($m) => $m->label === 'Released' && $m->note === 'Live on production');
    }

    public function test_notes_are_required_for_declines_deferrals_and_backward_moves(): void
    {
        Mail::fake();
        $this->actingAs($this->admin());

        foreach ([['approved', 'declined'], ['approved', 'deferred'], ['in_development', 'approved'], ['released', 'in_development'], ['declined', 'submitted']] as [$from, $to]) {
            $r = $this->make($from);
            $this->move($r, $to)->assertStatus(422);
            $this->move($r, $to, '   ')->assertStatus(422);
            $this->assertSame($from, $r->fresh()->status);
            $r->forceDelete();
        }
    }

    public function test_decline_and_defer_record_the_decision(): void
    {
        Mail::fake();
        $admin = $this->admin();
        $this->actingAs($admin);
        $r = $this->make('approved');

        $this->move($r, 'deferred', 'Budget freeze')->assertOk();

        $r->refresh();
        $this->assertSame('Budget freeze', $r->decision_note);
        $this->assertSame($admin->id, $r->decided_by);
        $this->assertNotNull($r->decided_at);
    }

    public static function disallowedMoves(): array
    {
        return [
            'approved → released (skips building)' => ['approved', 'released'],
            'approved → submitted'                 => ['approved', 'submitted'],
            'released → approved'                  => ['released', 'approved'],
            'declined → approved'                  => ['declined', 'approved'],
            'declined → in_development'            => ['declined', 'in_development'],
            'in_development → declined'            => ['in_development', 'declined'],
            'same status'                          => ['approved', 'approved'],
            'undecided request'                    => ['triaged', 'approved'],
            'deferred (uses decisions instead)'    => ['deferred', 'in_development'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('disallowedMoves')]
    public function test_disallowed_moves_are_refused_without_side_effects(string $from, string $to): void
    {
        Mail::fake();
        $this->actingAs($this->admin());
        $r = $this->make($from);

        $this->move($r, $to, 'because')->assertStatus(409);

        $this->assertSame($from, $r->fresh()->status);
        $this->assertCount(0, $r->events);
        Mail::assertNothingQueued();
    }

    public function test_unknown_status_is_a_validation_error(): void
    {
        $this->actingAs($this->admin());

        $this->move($this->make('approved'), 'banana')->assertStatus(422);
    }

    public function test_non_admin_is_forbidden(): void
    {
        $r = $this->make('approved');
        $this->actingAs(User::factory()->create(['account_type' => 'employee']));

        $this->move($r, 'in_development')->assertForbidden();
        $this->assertSame('approved', $r->fresh()->status);
    }

    public function test_review_page_offers_the_allowed_transitions(): void
    {
        $this->actingAs($this->admin());

        $this->get(route('software-requests.manage.review', $this->make('in_development')))
            ->assertInertia(fn ($page) => $page
                ->where('decidable', false)
                ->where('transitions', [
                    ['status' => 'released', 'note_required' => false],
                    ['status' => 'approved', 'note_required' => true],
                    ['status' => 'deferred', 'note_required' => true],
                ]));
    }

    public function test_status_change_shows_on_the_requesters_timeline(): void
    {
        Mail::fake();
        $this->actingAs($this->admin());
        $r = $this->make('approved');
        $this->move($r, 'in_development', 'Started')->assertOk();

        $this->actingAs($r->reporter)->get(route('software-requests.show', $r))
            ->assertInertia(fn ($page) => $page
                ->where('request.status', 'in_development')
                ->where('request.events.0.type', 'status_changed')
                ->where('request.events.0.meta', ['from' => 'approved', 'to' => 'in_development']));
    }

    public function test_agent_can_continue_after_an_admin_moves_the_request(): void
    {
        Mail::fake();
        config(['services.software_requests.agent_token_hash' => hash('sha256', 'tok')]);
        $this->actingAs($this->admin());
        $r = $this->make('approved');
        $this->move($r, 'in_development')->assertOk();

        $this->postJson('/api/software-requests-agent/SWR-2026-0001/status', ['status' => 'released'], ['Authorization' => 'Bearer tok'])
            ->assertOk()->assertJson(['status' => 'released']);
    }

    public function test_deferred_request_leaves_the_agent_queue_and_back_to_approved_returns_it(): void
    {
        Mail::fake();
        config(['services.software_requests.agent_token_hash' => hash('sha256', 'tok')]);
        $h = ['Authorization' => 'Bearer tok'];
        $this->actingAs($this->admin());
        $r = $this->make('approved');

        $this->move($r, 'deferred', 'Later')->assertOk();
        $this->getJson('/api/software-requests-agent/queue', $h)->assertOk()->assertJsonCount(0, 'data');

        $r->update(['status' => 'in_development']);
        $this->move($r, 'approved', 'Re-queued')->assertOk();
        $this->getJson('/api/software-requests-agent/queue', $h)->assertOk()->assertJsonCount(1, 'data');
    }
}

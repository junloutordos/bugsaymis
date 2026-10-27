<?php

namespace Tests\Feature\DocumentTracking;

use App\Models\Document;
use App\Models\DocumentRouting;
use App\Models\Planning\CalendarActivity;
use App\Models\Role;
use App\Notifications\RequestStatusNotification;
use App\Services\Planning\CalendarManageService;
use App\Services\Planning\CalendarProposalService;
use Database\Seeders\PlanningPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class ApprovalFlowTest extends TestCase
{
    use RefreshDatabase, BuildsApprovalChain;

    private function routingFor(Document $doc, $user): DocumentRouting
    {
        return $doc->routings()->where('receiver_id', $user->id)->firstOrFail();
    }

    private function decide($user, DocumentRouting $r, string $decision, array $extra = [])
    {
        return $this->actingAs($user)->postJson(route('document-tracking.decide', $r), array_merge(['decision' => $decision], $extra));
    }

    public function test_approvals_walk_the_chain_and_the_last_one_completes_the_document(): void
    {
        [$filer, $chief] = $this->filerWithChief();
        $h = $this->holdersForAllRoles();
        $doc = $this->fileDocument($this->chainType(), $filer);

        foreach ([$chief, $h['acct'], $h['bo'], $h['fad']] as $i => $approver) {
            $this->decide($approver, $this->routingFor($doc, $approver), 'approve', ['remarks' => 'ok'])->assertOk();
            $this->assertSame('In-Transit', $doc->fresh()->overall_status);
            $next = [$h['acct'], $h['bo'], $h['fad'], $h['ocd']][$i];
            $this->assertSame('Pending', $this->routingFor($doc, $next)->status);
            $this->assertSame($next->id, (int) $doc->fresh()->current_holder_id);
        }

        $this->decide($h['ocd'], $this->routingFor($doc, $h['ocd']), 'approve')->assertOk();

        $doc->refresh();
        $this->assertSame('Completed', $doc->overall_status);
        $this->assertNotNull($doc->completed_at);
        $this->assertNull($doc->current_holder_id);
        $this->assertSame(['approved'], $doc->routings()->pluck('decision')->unique()->values()->all());
    }

    public function test_only_the_pending_receiver_can_decide_and_only_on_approval_steps(): void
    {
        [$filer, $chief] = $this->filerWithChief();
        $h = $this->holdersForAllRoles();
        $doc = $this->fileDocument($this->chainType(), $filer);

        $this->decide($h['acct'], $this->routingFor($doc, $h['acct']), 'approve')->assertUnprocessable(); // still queued
        $this->decide($filer, $this->routingFor($doc, $chief), 'approve')->assertForbidden();             // someone else's step
        $this->decide($chief, $this->routingFor($doc, $chief), 'maybe')->assertUnprocessable();

        $plain = $this->user();
        $recipient = $this->user();
        $type = \App\Models\DocumentType::create(['name' => 'Memo', 'code' => 'M', 'lead_time_hours' => 24, 'routing_type' => 'manual', 'applicable_to' => 'internal']);
        $memo = $this->fileDocument($type, $plain, ['receiver_id' => $recipient->id]);
        $this->decide($recipient, $this->routingFor($memo, $recipient), 'approve')->assertUnprocessable(); // an action step, not an approval
    }

    public function test_when_two_holders_share_a_role_the_first_decision_wins_and_closes_the_other(): void
    {
        [$filer, $chief] = $this->filerWithChief();
        $h = $this->holdersForAllRoles();
        $second = $this->holder('Accountant');
        $doc = $this->fileDocument($this->chainType(), $filer);
        $this->decide($chief, $this->routingFor($doc, $chief), 'approve')->assertOk();
        $this->assertSame(2, $doc->routings()->where('sequence', 2)->where('status', 'Pending')->count());

        $this->decide($second, $this->routingFor($doc, $second), 'approve')->assertOk();

        $this->assertSame('Closed', $this->routingFor($doc, $h['acct'])->status);
        $this->assertSame('closed', $this->routingFor($doc, $h['acct'])->decision);
        $this->decide($h['acct'], $this->routingFor($doc, $h['acct']), 'approve')->assertUnprocessable();
        $this->assertSame(1, $doc->routings()->where('sequence', 3)->where('status', 'Pending')->count()); // the next step started exactly once
    }

    public function test_a_skipped_first_step_lets_the_second_step_decide(): void
    {
        [, $chief] = $this->filerWithChief();
        $h = $this->holdersForAllRoles();
        $doc = $this->fileDocument($this->chainType(), $chief);

        $this->decide($h['acct'], $this->routingFor($doc, $h['acct']), 'approve')->assertOk();

        $this->assertSame('Pending', $this->routingFor($doc, $h['bo'])->status);
    }

    public function test_rejecting_needs_confirmation_and_a_reason_and_is_final(): void
    {
        Notification::fake();
        Mail::fake();
        [$filer, $chief] = $this->filerWithChief();
        $this->holdersForAllRoles();
        $doc = $this->fileDocument($this->chainType(), $filer);
        $r = $this->routingFor($doc, $chief);

        $this->decide($chief, $r, 'reject', ['remarks' => 'No budget'])->assertUnprocessable()->assertJsonValidationErrors('confirm');   // not confirmed
        $this->decide($chief, $r, 'reject', ['confirm' => true])->assertUnprocessable()->assertJsonValidationErrors('remarks');            // no reason
        $this->decide($chief, $r, 'reject', ['confirm' => true, 'remarks' => 'no'])->assertUnprocessable()->assertJsonValidationErrors('remarks'); // too short
        $this->assertSame('In-Transit', $doc->fresh()->overall_status);

        $this->decide($chief, $r, 'reject', ['confirm' => true, 'remarks' => 'The budget is not available this quarter'])->assertOk();

        $doc->refresh();
        $this->assertSame('Rejected', $doc->overall_status);
        $this->assertNull($doc->current_holder_id);
        $this->assertSame('rejected', $r->fresh()->decision);
        $this->assertSame(0, $doc->routings()->whereIn('status', ['Pending', 'Queued', 'Received'])->count());
        Notification::assertSentTo($filer, RequestStatusNotification::class, fn ($n) => str_contains($n->newStatus, 'rejected') && str_contains((string) $n->remarks, 'not available'));
    }

    public function test_the_next_approver_is_notified_when_a_step_is_approved(): void
    {
        Notification::fake();
        Mail::fake();
        [$filer, $chief] = $this->filerWithChief();
        $h = $this->holdersForAllRoles();
        $doc = $this->fileDocument($this->chainType(), $filer);

        $this->decide($chief, $this->routingFor($doc, $chief), 'approve')->assertOk();

        Notification::assertSentTo($h['acct'], RequestStatusNotification::class);
    }

    public function test_mark_complete_and_act_cannot_bypass_unfinished_approval_steps(): void
    {
        [$filer, $chief] = $this->filerWithChief();
        $this->holdersForAllRoles();
        $admin = $this->holder('Administrator');
        $doc = $this->fileDocument($this->chainType(), $filer);

        $this->actingAs($filer)->post(route('document-tracking.complete', $doc))->assertStatus(403);
        $this->actingAs($admin)->postJson(route('document-tracking.complete', $doc))->assertForbidden();
        $this->actingAs($chief)->postJson(route('document-tracking.act', $this->routingFor($doc, $chief)), ['action_taken' => 'done'])->assertUnprocessable();
        $this->assertSame('In-Transit', $doc->fresh()->overall_status);
    }

    // ── Calendar of Activities link ──────────────────────────────────────────

    public function test_final_approval_finalizes_the_calendar_entry_even_for_a_proposal_the_filer_never_touched_again(): void
    {
        [$filer, $doc, $entry, , $chief, $h] = $this->filedCalendarProposal();
        $this->assertSame('proposed', $entry->fresh()->status);

        foreach ([$chief, $h['acct'], $h['bo'], $h['fad'], $h['ocd']] as $approver) {
            $this->decide($approver, $this->routingFor($doc, $approver), 'approve')->assertOk();
            $this->assertSame($approver->id === $h['ocd']->id ? 'programmed' : 'proposed', $entry->fresh()->status);
        }
    }

    public function test_rejection_restores_the_calendar(): void
    {
        [, $doc, $entry, $p, $chief] = $this->filedCalendarProposal();

        $this->decide($chief, $this->routingFor($doc, $chief), 'reject', ['confirm' => true, 'remarks' => 'Not aligned with the plan'])->assertOk();

        $this->assertSame('Rejected', $doc->fresh()->overall_status);
        $this->assertSame('reverted', $p->fresh()->status);
        $this->assertSame('programmed', $entry->fresh()->status);
        $this->assertSame(['2027-08-02'], $entry->fresh()->dates()->pluck('date')->map->format('Y-m-d')->all());
    }

    public function test_rejection_still_succeeds_when_the_calendar_drifted_and_tells_planning(): void
    {
        Notification::fake();
        Mail::fake();
        (new PlanningPermissionSeeder)->run();
        $planner = $this->holder('Planning Officer');
        [, $doc, $entry, $p, $chief] = $this->filedCalendarProposal();
        app(CalendarManageService::class)->update($entry->fresh(), ['title' => 'Science Fair', 'kind' => 'activity', 'dates' => ['2027-08-20'], 'budget' => 12000], $planner);

        $this->decide($chief, $this->routingFor($doc, $chief), 'reject', ['confirm' => true, 'remarks' => 'Not aligned with the plan'])->assertOk();

        $this->assertSame('Rejected', $doc->fresh()->overall_status);
        $this->assertSame('logged', $p->fresh()->status); // left for Planning to review
        Notification::assertSentTo($planner, RequestStatusNotification::class, fn ($n) => str_contains($n->newStatus, 'review'));
    }

    public function test_the_staged_review_action_cannot_forward_or_complete_past_an_approval_step(): void
    {
        [$filer, $chief] = $this->filerWithChief();
        $h = $this->holdersForAllRoles();
        $doc = $this->fileDocument($this->chainType(), $filer);
        $mine = $this->routingFor($doc, $chief);

        $this->actingAs($chief)->postJson(route('document-tracking.review', $mine), ['decision' => 'forward', 'forward_to' => $h['ocd']->id, 'action_taken' => 'skip ahead'])->assertUnprocessable();
        $this->actingAs($chief)->postJson(route('document-tracking.review', $mine), ['decision' => 'complete', 'completion_notes' => 'done'])->assertUnprocessable();

        $this->assertSame('In-Transit', $doc->fresh()->overall_status);
        $this->assertSame('Pending', $mine->fresh()->status);
    }

    public function test_rejected_and_withdrawn_documents_cannot_be_marked_complete(): void
    {
        [$filer, $chief] = $this->filerWithChief();
        $this->holdersForAllRoles();
        $admin = $this->holder('Administrator');
        $rejected = $this->fileDocument($this->chainType(), $filer);
        $this->decide($chief, $this->routingFor($rejected, $chief), 'reject', ['confirm' => true, 'remarks' => 'Not this year'])->assertOk();

        $this->actingAs($filer)->post(route('document-tracking.complete', $rejected))->assertForbidden();
        $this->actingAs($admin)->post(route('document-tracking.complete', $rejected))->assertForbidden();
        $this->assertSame('Rejected', $rejected->fresh()->overall_status);

        Document::whereKey($rejected->id)->update(['overall_status' => 'Cancelled']);
        $this->actingAs($filer)->post(route('document-tracking.complete', $rejected))->assertForbidden();
        $this->assertSame('Cancelled', $rejected->fresh()->overall_status);
    }

    public function test_returning_from_an_approval_step_does_not_let_the_filer_complete_the_document(): void
    {
        [$filer, $chief] = $this->filerWithChief();
        $h = $this->holdersForAllRoles();
        $doc = $this->fileDocument($this->chainType(), $filer);
        foreach ([$chief, $h['acct'], $h['bo'], $h['fad']] as $approver) {
            $this->decide($approver, $this->routingFor($doc, $approver), 'approve')->assertOk();
        }

        // the last approver sends it back: no step is Pending/Queued any more, but it was never approved
        $this->actingAs($h['ocd'])->postJson(route('document-tracking.return', $this->routingFor($doc, $h['ocd'])), ['return_reason' => 'Please revise the budget'])->assertRedirect();

        $this->actingAs($filer)->post(route('document-tracking.complete', $doc))->assertForbidden();
        $this->assertNotSame('Completed', $doc->fresh()->overall_status);
    }

    public function test_closed_documents_refuse_forward_return_and_acknowledge_from_their_cancelled_steps(): void
    {
        [$filer, $chief] = $this->filerWithChief();
        $h = $this->holdersForAllRoles();
        $doc = $this->fileDocument($this->chainType(), $filer);
        $this->decide($chief, $this->routingFor($doc, $chief), 'reject', ['confirm' => true, 'remarks' => 'Not this year'])->assertOk();
        $queued = $this->routingFor($doc, $h['acct']); // closed as Cancelled by the rejection

        $this->actingAs($h['acct'])->postJson(route('document-tracking.forward', $queued), ['receiver_id' => $h['ocd']->id])->assertUnprocessable();
        $this->actingAs($h['acct'])->postJson(route('document-tracking.return', $queued), ['return_reason' => 'x'])->assertUnprocessable();
        $this->actingAs($h['acct'])->postJson(route('document-tracking.receive', $queued))->assertUnprocessable();
        $this->assertSame('Cancelled', $queued->fresh()->status);
        $this->assertSame('Rejected', $doc->fresh()->overall_status);
    }
}

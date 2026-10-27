<?php

namespace Tests\Feature\Planning;

use App\Models\Planning\CalendarActivity;
use App\Models\Planning\CalendarDateChangeRequest;
use App\Models\Planning\CalendarProposal;
use App\Models\SchoolCalendarEvent;
use App\Models\User;
use App\Services\Planning\CalendarProposalService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ProposalRulesTest extends TestCase
{
    use RefreshDatabase;

    private const MSG = 'Cancelled Activities/Competitions is not sufficient to replace proposed Activities/Competitions.';

    private function svc(): CalendarProposalService
    {
        return app(CalendarProposalService::class);
    }

    private function user(): User
    {
        return User::factory()->create(['status' => 'active']);
    }

    /** A programmed calendar entry on the given dates. */
    private function act(array $dates, array $over = []): CalendarActivity
    {
        $budget = $over['budget'] ?? 10000;
        $a = CalendarActivity::create(array_merge([
            'kind' => 'activity', 'title' => 'Activity '.uniqid(), 'status' => 'programmed',
            'budget' => $budget, 'budget_remaining' => $budget, 'source' => 'planning',
            'proponent_id' => $this->user()->id,
        ], $over));
        foreach ($dates as $d) {
            $a->dates()->create(['date' => $d]);
        }

        return $a->fresh('dates');
    }

    private function dates(CalendarActivity $a): array
    {
        return $a->fresh()->dates()->pluck('date')->map(fn ($d) => $d->format('Y-m-d'))->all();
    }

    public function test_exact_match_needs_no_cancellation_and_settles_on_free_dates(): void
    {
        $a = $this->act(['2027-02-08'], ['title' => 'Foundation Day']);
        $p = $this->svc()->start($a->proponent, ['activity_id' => $a->id, 'title' => 'Foundation Day', 'budget' => 10000]);

        $this->assertFalse($this->svc()->requirements($p)['needs_cancellation']);
        $r = $this->svc()->selectDates($p, ['2027-02-08']);
        $this->assertSame('settled', $r['status']);
        $this->assertSame('settled', $p->fresh()->status);
    }

    public function test_budget_over_programmed_requires_cancellation(): void
    {
        $a = $this->act(['2027-02-08'], ['title' => 'Foundation Day']);
        $p = $this->svc()->start($a->proponent, ['activity_id' => $a->id, 'title' => 'Foundation Day', 'budget' => 15000]);

        $req = $this->svc()->requirements($p);
        $this->assertTrue($req['needs_cancellation']);
        $this->assertEquals(5000, $req['need']);
    }

    public function test_title_not_in_calendar_requires_cancellation(): void
    {
        $p = $this->svc()->start($this->user(), ['title' => 'Brand New Fair', 'budget' => 8000]);

        $req = $this->svc()->requirements($p);
        $this->assertTrue($req['needs_cancellation']);
        $this->assertEquals(8000, $req['need']);
    }

    public function test_date_only_change_skips_cancellation(): void
    {
        $a = $this->act(['2027-02-08'], ['title' => 'Foundation Day']);
        $p = $this->svc()->start($a->proponent, ['activity_id' => $a->id, 'title' => 'Foundation Day', 'budget' => 10000]);

        $this->assertFalse($this->svc()->requirements($p)['needs_cancellation']);
        $this->assertSame('settled', $this->svc()->selectDates($p, ['2027-02-15'])['status']);
    }

    public function test_insufficient_cancellation_returns_exact_message_then_sufficient_passes(): void
    {
        $p = $this->svc()->start($this->user(), ['title' => 'Brand New Fair', 'budget' => 15000]);
        $small = $this->act(['2027-03-01'], ['budget' => 6000]);
        $big = $this->act(['2027-03-02'], ['budget' => 10000]);

        $res = $this->svc()->setCancellations($p, [$small->id]);
        $this->assertFalse($res['ok']);
        $this->assertSame(self::MSG, $res['message']);
        $this->assertEquals(9000, $res['shortfall']);

        $res = $this->svc()->setCancellations($p, [$small->id, $big->id]);
        $this->assertTrue($res['ok']);
        $this->assertNull($res['message']);
    }

    public function test_select_dates_is_refused_while_cancellation_is_insufficient(): void
    {
        $p = $this->svc()->start($this->user(), ['title' => 'Brand New Fair', 'budget' => 15000]);
        $this->svc()->setCancellations($p, [$this->act(['2027-03-01'], ['budget' => 1000])->id]);

        $this->expectException(ValidationException::class);
        $this->svc()->selectDates($p, ['2027-03-10']);
    }

    public function test_conflict_accepts_temporarily_and_asks_the_date_holder_within_three_working_days(): void
    {
        Carbon::setTestNow('2027-01-28 09:00:00'); // Thursday
        $holderAct = $this->act(['2027-03-09', '2027-03-10']);
        $a = $this->act(['2027-03-16'], ['title' => 'Mine']);
        $p = $this->svc()->start($a->proponent, ['activity_id' => $a->id, 'title' => 'Mine', 'budget' => 10000]);

        $r = $this->svc()->selectDates($p, ['2027-03-10', '2027-03-11']);

        $this->assertSame('awaiting_confirmation', $r['status']);
        $req = CalendarDateChangeRequest::firstOrFail();
        $this->assertSame($holderAct->proponent_id, $req->holder_id);
        $this->assertSame(['2027-03-10'], $req->requested_dates);
        $this->assertSame('pending', $req->status);
        $this->assertSame('2027-02-02', $req->due_at->format('Y-m-d')); // Thu + 3 working days
        Carbon::setTestNow();
    }

    public function test_reject_keeps_original_dates_and_sends_proponent_back_to_pick_again(): void
    {
        $holderAct = $this->act(['2027-03-10']);
        $a = $this->act(['2027-03-16'], ['title' => 'Mine']);
        $p = $this->svc()->start($a->proponent, ['activity_id' => $a->id, 'title' => 'Mine', 'budget' => 10000]);
        $this->svc()->selectDates($p, ['2027-03-10']);

        $this->svc()->respond(CalendarDateChangeRequest::firstOrFail(), false);

        $this->assertSame('draft', $p->fresh()->status);
        $this->assertSame(['2027-03-10'], $this->dates($holderAct));
        $this->assertSame('rejected', CalendarDateChangeRequest::firstOrFail()->status);
    }

    public function test_accept_chain_creates_child_request_then_settles_when_clear(): void
    {
        $first = $this->act(['2027-03-10']);
        $second = $this->act(['2027-03-17']);
        $a = $this->act(['2027-03-24'], ['title' => 'Mine']);
        $p = $this->svc()->start($a->proponent, ['activity_id' => $a->id, 'title' => 'Mine', 'budget' => 10000]);
        $this->svc()->selectDates($p, ['2027-03-10']);

        $root = CalendarDateChangeRequest::firstOrFail();
        $this->svc()->respond($root, true, ['2027-03-17']); // first moves onto second's date
        $child = CalendarDateChangeRequest::where('parent_id', $root->id)->firstOrFail();
        $this->assertSame($second->proponent_id, $child->holder_id);
        $this->assertSame(2, (int) $child->depth);
        $this->assertSame('awaiting_confirmation', $p->fresh()->status);

        $this->svc()->respond($child, true, ['2027-03-31']);
        $this->assertSame('settled', $p->fresh()->status);
    }

    public function test_accepting_onto_the_proposals_own_dates_is_refused(): void
    {
        $this->act(['2027-03-10']);
        $a = $this->act(['2027-03-24'], ['title' => 'Mine']);
        $p = $this->svc()->start($a->proponent, ['activity_id' => $a->id, 'title' => 'Mine', 'budget' => 10000]);
        $this->svc()->selectDates($p, ['2027-03-10']);

        $this->expectException(ValidationException::class);
        $this->svc()->respond(CalendarDateChangeRequest::firstOrFail(), true, ['2027-03-10']);
    }

    public function test_holderless_conflict_is_escalated_to_planning(): void
    {
        $this->act(['2027-03-10'], ['proponent_id' => null]);
        $a = $this->act(['2027-03-24'], ['title' => 'Mine']);
        $p = $this->svc()->start($a->proponent, ['activity_id' => $a->id, 'title' => 'Mine', 'budget' => 10000]);
        $this->svc()->selectDates($p, ['2027-03-10']);

        $this->assertSame('escalated', CalendarDateChangeRequest::firstOrFail()->status);
    }

    public function test_concurrent_flag_and_cancelled_entries_never_conflict(): void
    {
        $this->act(['2027-04-05'], ['allows_concurrent' => true]);
        $gone = $this->act(['2027-04-06'], ['status' => 'cancelled']);
        $a = $this->act(['2027-04-20'], ['title' => 'Mine']);
        $p = $this->svc()->start($a->proponent, ['activity_id' => $a->id, 'title' => 'Mine', 'budget' => 10000]);

        $this->assertSame('settled', $this->svc()->selectDates($p, ['2027-04-05', '2027-04-06'])['status']);
        $this->assertSame(0, CalendarDateChangeRequest::count());
    }

    public function test_dates_of_activities_being_cancelled_by_the_proposal_are_free(): void
    {
        $victim = $this->act(['2027-04-12'], ['budget' => 20000]);
        $p = $this->svc()->start($this->user(), ['title' => 'Brand New Fair', 'budget' => 15000]);
        $this->svc()->setCancellations($p, [$victim->id]);

        $this->assertSame('settled', $this->svc()->selectDates($p, ['2027-04-12'])['status']);
    }

    public function test_a_cancelled_activity_cannot_be_reserved_by_two_open_proposals(): void
    {
        $victim = $this->act(['2027-04-12'], ['budget' => 20000]);
        $one = $this->svc()->start($this->user(), ['title' => 'One', 'budget' => 5000]);
        $two = $this->svc()->start($this->user(), ['title' => 'Two', 'budget' => 5000]);
        $this->svc()->setCancellations($one, [$victim->id]);

        $this->expectException(ValidationException::class);
        $this->svc()->setCancellations($two, [$victim->id]);
    }

    public function test_apply_updates_calendar_and_revert_restores_everything(): void
    {
        $victim = $this->act(['2027-05-03'], ['budget' => 20000, 'title' => 'Victim']);
        $holder = $this->act(['2027-05-10'], ['title' => 'Holder']);
        $p = $this->svc()->start($this->user(), ['title' => 'Brand New Fair', 'budget' => 15000]);
        $this->svc()->setCancellations($p, [$victim->id]);
        $this->svc()->selectDates($p, ['2027-05-10', '2027-05-11']);
        $this->svc()->respond(CalendarDateChangeRequest::firstOrFail(), true, ['2027-05-24']);
        $this->assertSame('settled', $p->fresh()->status);

        $this->svc()->apply($p, 9001);

        $new = CalendarActivity::where('title', 'Brand New Fair')->firstOrFail();
        $this->assertSame('proposed', $new->status);
        $this->assertSame(9001, (int) $new->document_id);
        $this->assertSame(['2027-05-10', '2027-05-11'], $this->dates($new));
        $this->assertSame('cancelled', $victim->fresh()->status);
        $this->assertSame(['2027-05-24'], $this->dates($holder));
        $this->assertSame('rescheduled', $holder->fresh()->status);
        $this->assertSame('logged', $p->fresh()->status);

        $this->svc()->revert($p);

        $this->assertNull(CalendarActivity::where('title', 'Brand New Fair')->first());
        $this->assertSame('programmed', $victim->fresh()->status);
        $this->assertEquals(20000, $victim->fresh()->budget_remaining);
        $this->assertSame(['2027-05-10'], $this->dates($holder));
        $this->assertSame('programmed', $holder->fresh()->status);
        $this->assertSame('reverted', $p->fresh()->status);
    }

    public function test_second_apply_for_a_date_taken_meanwhile_fails_and_sends_proposal_back_to_draft(): void
    {
        $a = $this->act(['2027-06-01'], ['title' => 'First']);
        $b = $this->act(['2027-06-02'], ['title' => 'Second']);
        $pa = $this->svc()->start($a->proponent, ['activity_id' => $a->id, 'title' => 'First', 'budget' => 10000]);
        $pb = $this->svc()->start($b->proponent, ['activity_id' => $b->id, 'title' => 'Second', 'budget' => 10000]);
        $this->svc()->selectDates($pa, ['2027-06-15']);
        $this->svc()->selectDates($pb, ['2027-06-15']); // both settle: nothing on 06-15 yet

        $this->svc()->apply($pa, 1);
        try {
            $this->svc()->apply($pb, 2);
            $this->fail('second apply should be refused');
        } catch (ValidationException) {
        }

        $this->assertSame('draft', $pb->fresh()->status);
        $this->assertSame(['2027-06-02'], $this->dates($b));
    }

    public function test_finalize_turns_proposed_entries_back_into_programmed(): void
    {
        $a = $this->act(['2027-06-01'], ['title' => 'First']);
        $p = $this->svc()->start($a->proponent, ['activity_id' => $a->id, 'title' => 'First', 'budget' => 10000]);
        $this->svc()->selectDates($p, ['2027-06-01']);
        $this->svc()->apply($p, 5);
        $this->assertSame('proposed', $a->fresh()->status);

        $this->svc()->finalize($p->fresh());

        $this->assertSame('programmed', $a->fresh()->status);
    }

    public function test_warnings_flag_weekends_and_school_holidays(): void
    {
        $admin = $this->user();
        SchoolCalendarEvent::create(['date' => '2027-06-08', 'event_type' => 'holiday', 'title' => 'Eid', 'created_by' => $admin->id]);

        $w = app(\App\Services\Planning\CalendarService::class)->warnings(['2027-06-05', '2027-06-08', '2027-06-09']);

        $this->assertSame(['2027-06-05', '2027-06-08'], array_column($w, 'date'));
    }

    public function test_child_rejection_sends_the_parent_holder_back_to_pick_another_date(): void
    {
        $first = $this->act(['2027-03-10']);
        $second = $this->act(['2027-03-17']);
        $a = $this->act(['2027-03-24'], ['title' => 'Mine']);
        $p = $this->svc()->start($a->proponent, ['activity_id' => $a->id, 'title' => 'Mine', 'budget' => 10000]);
        $this->svc()->selectDates($p, ['2027-03-10']);
        $root = CalendarDateChangeRequest::firstOrFail();
        $this->svc()->respond($root, true, ['2027-03-17']);
        $child = CalendarDateChangeRequest::where('parent_id', $root->id)->firstOrFail();

        $this->svc()->respond($child, false);

        $this->assertSame('pending', $root->fresh()->status);
        $this->assertNull($root->fresh()->new_dates);
        $this->assertSame('awaiting_confirmation', $p->fresh()->status);
        $this->assertSame(['2027-03-17'], $this->dates($second));
    }

    public function test_stale_reservations_stop_blocking_other_proposals(): void
    {
        $victim = $this->act(['2027-04-12'], ['budget' => 20000]);
        $one = $this->svc()->start($this->user(), ['title' => 'One', 'budget' => 5000]);
        $two = $this->svc()->start($this->user(), ['title' => 'Two', 'budget' => 5000]);
        $this->svc()->setCancellations($one, [$victim->id]);
        \Illuminate\Support\Facades\DB::table('calendar_proposals')->where('id', $one->id)->update(['updated_at' => now()->subDays(15)]);

        $this->assertTrue($this->svc()->setCancellations($two, [$victim->id])['ok']);
    }

    public function test_a_person_cannot_keep_more_than_five_proposals_open(): void
    {
        $user = $this->user();
        for ($i = 1; $i <= 5; $i++) {
            $this->svc()->start($user, ['title' => "P{$i}", 'budget' => 1]);
        }

        try {
            $this->svc()->start($user, ['title' => 'P6', 'budget' => 1]);
            $this->fail('the sixth open proposal should be refused');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('proposal', $e->errors());
        }
        // other people are unaffected, and finishing one frees a slot
        $this->svc()->start($this->user(), ['title' => 'Other', 'budget' => 1]);
        $this->svc()->discard(CalendarProposal::where('proponent_id', $user->id)->first());
        $this->svc()->start($user, ['title' => 'P6', 'budget' => 1]);
        $this->assertSame(5, CalendarProposal::where('proponent_id', $user->id)->count());
    }

    public function test_stale_accepted_moves_do_not_survive_a_replan(): void
    {
        $b = $this->act(['2027-03-10']);
        $c = $this->act(['2027-03-11']);
        $mine = $this->act(['2027-03-24'], ['title' => 'Mine']);
        $p = $this->svc()->start($mine->proponent, ['activity_id' => $mine->id, 'title' => 'Mine', 'budget' => 10000]);
        $this->svc()->selectDates($p, ['2027-03-10', '2027-03-11']);
        $this->svc()->respond(CalendarDateChangeRequest::where('affected_activity_id', $b->id)->firstOrFail(), true, ['2027-03-30']);
        $this->svc()->respond(CalendarDateChangeRequest::where('affected_activity_id', $c->id)->firstOrFail(), false);
        $this->assertSame('draft', $p->fresh()->status);

        $this->svc()->selectDates($p->fresh(), ['2027-04-05']); // free: nobody needs to move any more
        $this->svc()->apply($p->fresh(), 1);

        $this->assertSame(['2027-03-10'], $this->dates($b));
        $this->assertSame('programmed', $b->fresh()->status);
    }

    public function test_a_rejected_child_request_expires_its_siblings(): void
    {
        $b = $this->act(['2027-03-10']);
        $c = $this->act(['2027-03-17']);
        $d = $this->act(['2027-03-18']);
        $mine = $this->act(['2027-03-24'], ['title' => 'Mine']);
        $p = $this->svc()->start($mine->proponent, ['activity_id' => $mine->id, 'title' => 'Mine', 'budget' => 10000]);
        $this->svc()->selectDates($p, ['2027-03-10']);
        $root = CalendarDateChangeRequest::firstOrFail();
        $this->svc()->respond($root, true, ['2027-03-17', '2027-03-18']); // lands on C and D
        $forC = CalendarDateChangeRequest::where('affected_activity_id', $c->id)->firstOrFail();
        $forD = CalendarDateChangeRequest::where('affected_activity_id', $d->id)->firstOrFail();
        $this->svc()->respond($forD, true, ['2027-04-20']);
        $this->svc()->respond($forC, false);

        $this->assertSame('expired', $forD->fresh()->status);

        $this->svc()->respond($root->fresh(), true, ['2027-05-04']); // B picks a free date this time
        $this->assertSame('settled', $p->fresh()->status);
        $this->svc()->apply($p->fresh(), 2);
        $this->assertSame(['2027-03-18'], $this->dates($d)); // D was never needed to move
    }

    public function test_sufficiency_is_rechecked_when_the_proposal_is_logged(): void
    {
        $me = $this->user();
        $programmed = $this->act(['2027-06-01'], ['title' => 'Big', 'budget' => 100000, 'proponent_id' => $me->id]);
        $victim = $this->act(['2027-06-02'], ['budget' => 20000]);
        $p = $this->svc()->start($me, ['activity_id' => $programmed->id, 'title' => 'Big', 'budget' => 120000]);
        $this->svc()->setCancellations($p, [$victim->id]);
        $this->svc()->selectDates($p, ['2027-06-08']);
        // Planning lowers the programmed budget while the proposal is settled
        app(\App\Services\Planning\CalendarManageService::class)->update($programmed->fresh(), ['title' => 'Big', 'kind' => 'activity', 'dates' => ['2027-06-01'], 'budget' => 50000], $this->user());

        try {
            $this->svc()->apply($p->fresh(), 3);
            $this->fail('logging should be refused once the cancellations no longer cover the budget');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('cancellations', $e->errors());
        }
        $this->assertSame('draft', $p->fresh()->status);
        $this->assertSame('programmed', $victim->fresh()->status);
    }

    public function test_a_stale_copy_of_a_logged_proposal_cannot_be_applied_again(): void
    {
        $a = $this->act(['2027-06-01'], ['title' => 'First']);
        $p = $this->svc()->start($a->proponent, ['activity_id' => $a->id, 'title' => 'First', 'budget' => 10000]);
        $this->svc()->selectDates($p, ['2027-06-15']);
        $stale = CalendarProposal::findOrFail($p->id);
        $this->svc()->apply($p, 1);

        $this->expectException(ValidationException::class);
        $this->svc()->apply($stale, 2);
    }

    public function test_apply_takes_the_calendar_lock_row_that_serialises_concurrent_logging(): void
    {
        $a = $this->act(['2027-06-01'], ['title' => 'First']);
        $p = $this->svc()->start($a->proponent, ['activity_id' => $a->id, 'title' => 'First', 'budget' => 10000]);
        $this->svc()->selectDates($p, ['2027-06-15']);

        $this->svc()->apply($p, 1);

        $this->assertSame(1, \Illuminate\Support\Facades\DB::table('calendar_locks')->where('name', 'apply')->count());
    }

    public function test_an_entry_already_pending_approval_cannot_be_followed_by_a_second_proposal(): void
    {
        $a = $this->act(['2027-06-01'], ['title' => 'First', 'status' => 'proposed']);

        $this->expectException(ValidationException::class);
        $this->svc()->start($a->proponent, ['activity_id' => $a->id, 'title' => 'First', 'budget' => 10000]);
    }
}

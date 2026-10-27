<?php

namespace Tests\Feature\Planning;

use App\Models\Permission;
use App\Models\Planning\CalendarActivity;
use App\Models\Planning\CalendarDateChangeRequest;
use App\Models\Planning\CalendarProposal;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PlanningPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProposalApiTest extends TestCase
{
    use RefreshDatabase;

    private function employee(): User
    {
        $u = User::factory()->create(['status' => 'active', 'account_type' => 'employee']);
        $role = Role::firstOrCreate(['name' => 'Staff']);
        $role->permissions()->syncWithoutDetaching([Permission::firstOrCreate(['name' => 'documents.view'], ['module' => 'Documents'])->id]);
        $u->roles()->attach($role->id);

        return $u;
    }

    private function act(array $dates, array $over = []): CalendarActivity
    {
        $budget = $over['budget'] ?? 10000;
        $a = CalendarActivity::create(array_merge([
            'kind' => 'activity', 'title' => 'Act '.uniqid(), 'status' => 'programmed',
            'budget' => $budget, 'budget_remaining' => $budget, 'source' => 'planning',
        ], $over));
        foreach ($dates as $d) {
            $a->dates()->create(['date' => $d]);
        }

        return $a;
    }

    public function test_options_offer_only_my_own_entries_and_hide_other_budgets_in_the_cancellable_list(): void
    {
        $me = $this->employee();
        $mine = $this->act(['2027-02-08'], ['proponent_id' => $me->id, 'title' => 'Mine']);
        $theirs = $this->act(['2027-02-09'], ['proponent_id' => $this->employee()->id, 'title' => 'Theirs']);
        $this->act(['2027-02-10'], ['status' => 'cancelled', 'title' => 'Gone']);

        $res = $this->actingAs($me)->getJson(route('planning.proposals.options'))->assertOk()->json();

        $this->assertSame(['Mine'], array_column($res['activities'], 'title'));
        $this->assertEquals(10000, $res['activities'][0]['budget']);
        $this->assertEqualsCanonicalizing(['Mine', 'Theirs'], array_column($res['cancellable'], 'title'));

        // the entry a proposal follows can't be cancelled to fund itself; other people's budgets stay hidden
        $res = $this->actingAs($me)->getJson(route('planning.proposals.options', ['exclude' => $mine->id]))->json();
        $this->assertSame(['Theirs'], array_column($res['cancellable'], 'title'));
        $this->assertArrayNotHasKey('budget', $res['cancellable'][0]);
    }

    public function test_start_returns_the_requirements_for_a_title_not_in_the_calendar(): void
    {
        $res = $this->actingAs($this->employee())->postJson(route('planning.proposals.start'), ['title' => 'Brand New Fair', 'budget' => 8000, 'kind' => 'activity'])
            ->assertCreated()->json();

        $this->assertSame('draft', $res['status']);
        $this->assertTrue($res['requirements']['needs_cancellation']);
        $this->assertFalse($res['sufficiency']['ok']);
    }

    public function test_cancellation_verdict_hides_amounts_from_plain_users_but_not_budget_holders(): void
    {
        (new PlanningPermissionSeeder)->run();
        $plain = $this->employee();
        $victim = $this->act(['2027-03-01'], ['budget' => 1000]);
        $id = $this->actingAs($plain)->postJson(route('planning.proposals.start'), ['title' => 'Fair', 'budget' => 8000])->json('id');

        $res = $this->actingAs($plain)->postJson(route('planning.proposals.cancellations', $id), ['cancelled_ids' => [$victim->id]])->assertOk()->json();
        $this->assertFalse($res['sufficiency']['ok']);
        $this->assertSame('Cancelled Activities/Competitions is not sufficient to replace proposed Activities/Competitions.', $res['sufficiency']['message']);
        $this->assertArrayNotHasKey('shortfall', $res['sufficiency']);

        $officer = $this->employee();
        $officer->roles()->attach(Role::where('name', 'Budget Officer')->firstOrFail()->id);
        $victim2 = $this->act(['2027-03-02'], ['budget' => 1000]);
        $id2 = $this->actingAs($officer)->postJson(route('planning.proposals.start'), ['title' => 'Fair 2', 'budget' => 8000])->json('id');
        $res = $this->actingAs($officer)->postJson(route('planning.proposals.cancellations', $id2), ['cancelled_ids' => [$victim2->id]])->assertOk()->json();
        $this->assertEquals(7000, $res['sufficiency']['shortfall']);
    }

    public function test_dates_with_a_conflict_wait_for_the_holder_and_report_who(): void
    {
        $me = $this->employee();
        $holder = $this->employee();
        $this->act(['2027-03-10'], ['proponent_id' => $holder->id, 'title' => 'Holder Act']);
        $mine = $this->act(['2027-03-24'], ['proponent_id' => $me->id, 'title' => 'Mine']);
        $id = $this->actingAs($me)->postJson(route('planning.proposals.start'), ['activity_id' => $mine->id, 'title' => 'Mine', 'budget' => 10000])->json('id');

        $res = $this->actingAs($me)->postJson(route('planning.proposals.dates', $id), ['dates' => ['2027-03-10', '2027-03-13']])->assertOk()->json();

        $this->assertSame('awaiting_confirmation', $res['status']);
        $this->assertSame('Waiting confirmation from proponent of changed dates.', $res['message']);
        $this->assertSame($holder->name, $res['requests'][0]['holder_name']);
        $this->assertSame('Holder Act', $res['requests'][0]['activity_title']);
        $this->assertSame(['weekend'], array_column($res['warnings'], 'type')); // 2027-03-13 is a Saturday
    }

    public function test_dates_are_required_and_other_users_cannot_touch_my_proposal(): void
    {
        $me = $this->employee();
        $id = $this->actingAs($me)->postJson(route('planning.proposals.start'), ['title' => 'X', 'budget' => 0])->json('id');

        $this->actingAs($me)->postJson(route('planning.proposals.dates', $id), ['dates' => []])->assertUnprocessable();
        $this->actingAs($this->employee())->postJson(route('planning.proposals.dates', $id), ['dates' => ['2027-05-03']])->assertForbidden();
        $this->actingAs($this->employee())->getJson(route('planning.proposals.show', $id))->assertForbidden();
    }

    public function test_holder_accepts_with_new_dates_and_the_proposal_settles(): void
    {
        $me = $this->employee();
        $holder = $this->employee();
        $this->act(['2027-03-10'], ['proponent_id' => $holder->id]);
        $mine = $this->act(['2027-03-24'], ['proponent_id' => $me->id, 'title' => 'Mine']);
        $id = $this->actingAs($me)->postJson(route('planning.proposals.start'), ['activity_id' => $mine->id, 'title' => 'Mine', 'budget' => 10000])->json('id');
        $this->actingAs($me)->postJson(route('planning.proposals.dates', $id), ['dates' => ['2027-03-10']]);
        $req = CalendarDateChangeRequest::firstOrFail();

        $this->actingAs($this->employee())->postJson(route('planning.change-requests.respond', $req), ['accept' => true, 'new_dates' => ['2027-04-07']])->assertForbidden();
        $this->actingAs($holder)->postJson(route('planning.change-requests.respond', $req), ['accept' => true])->assertUnprocessable(); // no new dates
        $this->actingAs($holder)->postJson(route('planning.change-requests.respond', $req), ['accept' => true, 'new_dates' => ['2027-04-07']])
            ->assertOk()->assertJson(['proposal_status' => 'settled']);

        $this->assertSame('settled', CalendarProposal::findOrFail($id)->status);
    }

    public function test_override_holders_answer_for_escalated_requests_with_no_holder(): void
    {
        (new PlanningPermissionSeeder)->run();
        $me = $this->employee();
        $this->act(['2027-03-10'], ['proponent_id' => null]);
        $mine = $this->act(['2027-03-24'], ['proponent_id' => $me->id, 'title' => 'Mine']);
        $id = $this->actingAs($me)->postJson(route('planning.proposals.start'), ['activity_id' => $mine->id, 'title' => 'Mine', 'budget' => 10000])->json('id');
        $this->actingAs($me)->postJson(route('planning.proposals.dates', $id), ['dates' => ['2027-03-10']]);
        $req = CalendarDateChangeRequest::firstOrFail();
        $this->assertSame('escalated', $req->status);

        $this->actingAs($me)->postJson(route('planning.change-requests.respond', $req), ['accept' => false])->assertForbidden();

        $planner = $this->employee();
        $planner->roles()->attach(Role::where('name', 'Planning Officer')->firstOrFail()->id);
        $this->actingAs($planner)->postJson(route('planning.change-requests.respond', $req), ['accept' => false])->assertOk();
        $this->assertSame('draft', CalendarProposal::findOrFail($id)->status);
    }

    public function test_change_request_inbox_lists_my_open_requests_only(): void
    {
        $me = $this->employee();
        $holder = $this->employee();
        $this->act(['2027-03-10'], ['proponent_id' => $holder->id, 'title' => 'Held']);
        $mine = $this->act(['2027-03-24'], ['proponent_id' => $me->id, 'title' => 'Mine']);
        $id = $this->actingAs($me)->postJson(route('planning.proposals.start'), ['activity_id' => $mine->id, 'title' => 'Mine', 'budget' => 10000])->json('id');
        $this->actingAs($me)->postJson(route('planning.proposals.dates', $id), ['dates' => ['2027-03-10']]);

        $rows = $this->actingAs($holder)->getJson(route('planning.change-requests.index'))->assertOk()->json('requests');
        $this->assertCount(1, $rows);
        $this->assertSame('Held', $rows[0]['activity']['title']);
        $this->assertSame($me->name, $rows[0]['proponent_name']);
        $this->assertSame([], $this->actingAs($me)->getJson(route('planning.change-requests.index'))->json('requests'));
    }

    public function test_draft_proposals_can_be_discarded_but_logged_ones_cannot(): void
    {
        $me = $this->employee();
        $id = $this->actingAs($me)->postJson(route('planning.proposals.start'), ['title' => 'X', 'budget' => 0])->json('id');

        $this->actingAs($me)->deleteJson(route('planning.proposals.discard', $id))->assertOk();
        $this->assertNull(CalendarProposal::find($id));

        $logged = CalendarProposal::create(['proponent_id' => $me->id, 'title' => 'Y', 'status' => 'logged']);
        $this->actingAs($me)->deleteJson(route('planning.proposals.discard', $logged))->assertUnprocessable();
    }
}

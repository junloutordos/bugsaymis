<?php

namespace Tests\Feature\DocumentTracking;

use App\Models\Document;
use App\Models\DocumentType;
use App\Models\Permission;
use App\Models\Planning\CalendarActivity;
use App\Models\Planning\CalendarProposal;
use App\Models\Role;
use App\Models\User;
use App\Services\Planning\CalendarProposalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class CalendarProposalFlowTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $u = User::factory()->create(['status' => 'active', 'account_type' => 'employee']);
        $u->roles()->attach(Role::firstOrCreate(['name' => 'Administrator'])->id);

        return $u;
    }

    private function staff(): User
    {
        $u = User::factory()->create(['status' => 'active', 'account_type' => 'employee']);
        $role = Role::firstOrCreate(['name' => 'Staff']);
        $role->permissions()->syncWithoutDetaching([Permission::firstOrCreate(['name' => 'documents.view'], ['module' => 'Documents'])->id]);
        $u->roles()->attach($role->id);

        return $u;
    }

    private function type(bool $calendar = true): DocumentType
    {
        $t = DocumentType::create(['name' => $calendar ? 'Activity Proposal' : 'Letter', 'code' => $calendar ? 'APR' : 'LTR', 'lead_time_hours' => 24, 'routing_type' => 'manual', 'applicable_to' => 'internal']);
        $t->forceFill(['requires_calendar' => $calendar])->save();

        return $t;
    }

    /** A settled proposal following one of $user's own calendar entries, on a free date. */
    private function settled(User $user, string $date = '2027-08-16'): array
    {
        $a = CalendarActivity::create(['kind' => 'activity', 'title' => 'Science Fair', 'status' => 'programmed', 'budget' => 10000, 'budget_remaining' => 10000, 'source' => 'planning', 'proponent_id' => $user->id]);
        $a->dates()->create(['date' => '2027-08-02']);
        $svc = app(CalendarProposalService::class);
        $p = $svc->start($user, ['activity_id' => $a->id, 'title' => 'Science Fair', 'budget' => 10000]);
        $svc->selectDates($p, [$date]);

        return [$a, $p->fresh()];
    }

    private function payload(DocumentType $t, array $over = []): array
    {
        return array_merge(['origin_type' => 'internal', 'document_type_id' => $t->id, 'subject' => 'Science Fair proposal', 'priority' => 'Normal', 'urgency' => 'Normal'], $over);
    }

    public function test_calendar_types_demand_a_settled_proposal_of_the_filer(): void
    {
        $me = $this->admin();
        $t = $this->type();
        [, $mine] = $this->settled($me);

        $this->actingAs($me)->postJson(route('document-tracking.store'), $this->payload($t))->assertUnprocessable()->assertJsonValidationErrors('calendar_proposal_id');

        $draft = CalendarProposal::create(['proponent_id' => $me->id, 'title' => 'x', 'status' => 'draft']);
        $this->actingAs($me)->postJson(route('document-tracking.store'), $this->payload($t, ['calendar_proposal_id' => $draft->id]))->assertUnprocessable()->assertJsonValidationErrors('calendar_proposal_id');

        $other = $this->admin();
        $this->actingAs($other)->postJson(route('document-tracking.store'), $this->payload($t, ['calendar_proposal_id' => $mine->id]))->assertUnprocessable()->assertJsonValidationErrors('calendar_proposal_id');
        $this->assertSame(0, Document::count());
    }

    public function test_logging_applies_the_proposal_to_the_calendar(): void
    {
        $me = $this->admin();
        [$a, $p] = $this->settled($me);

        $this->actingAs($me)->postJson(route('document-tracking.store'), $this->payload($this->type(), ['calendar_proposal_id' => $p->id]))->assertRedirect();

        $doc = Document::firstOrFail();
        $this->assertSame($p->id, (int) $doc->calendar_proposal_id);
        $this->assertSame($a->id, (int) $doc->calendar_activity_id);
        $this->assertSame('logged', $p->fresh()->status);
        $this->assertSame('proposed', $a->fresh()->status);
        $this->assertSame($doc->id, (int) $a->fresh()->document_id);
        $this->assertSame(['2027-08-16'], $a->fresh()->dates()->pluck('date')->map->format('Y-m-d')->all());
    }

    public function test_a_date_taken_meanwhile_files_nothing_and_sends_the_proposal_back_to_draft(): void
    {
        $me = $this->admin();
        [, $p] = $this->settled($me);
        $thief = CalendarActivity::create(['kind' => 'activity', 'title' => 'Thief', 'status' => 'programmed', 'budget' => 1, 'budget_remaining' => 1, 'source' => 'planning']);
        $thief->dates()->create(['date' => '2027-08-16']);

        $this->actingAs($me)->postJson(route('document-tracking.store'), $this->payload($this->type(), ['calendar_proposal_id' => $p->id]))
            ->assertUnprocessable()->assertJsonValidationErrors('dates');

        $this->assertSame(0, Document::count());
        $this->assertSame('draft', $p->fresh()->status);
    }

    public function test_types_without_the_flag_are_unaffected(): void
    {
        $this->actingAs($this->admin())->postJson(route('document-tracking.store'), $this->payload($this->type(false)))->assertRedirect();

        $this->assertSame(1, Document::count());
        $this->assertNull(Document::firstOrFail()->calendar_proposal_id);
    }

    public function test_only_someone_other_than_the_filer_completing_the_document_makes_the_entry_programmed(): void
    {
        $me = $this->admin();
        [$a, $p] = $this->settled($me);
        $this->actingAs($me)->postJson(route('document-tracking.store'), $this->payload($this->type(), ['calendar_proposal_id' => $p->id]));
        $doc = Document::firstOrFail();

        // the filer closing their own document is not an approval
        $this->actingAs($me)->post(route('document-tracking.complete', $doc))->assertRedirect();
        $this->assertSame('Completed', $doc->fresh()->overall_status);
        $this->assertSame('proposed', $a->fresh()->status);

        // a different approver completing it is
        Document::whereKey($doc->id)->update(['overall_status' => 'In-Transit', 'completed_at' => null]);
        $this->actingAs($this->admin())->post(route('document-tracking.complete', $doc))->assertRedirect();
        $this->assertSame('programmed', $a->fresh()->status);
    }

    public function test_withdrawing_cancels_the_document_and_restores_the_calendar(): void
    {
        $me = $this->admin();
        [$a, $p] = $this->settled($me);
        $this->actingAs($me)->postJson(route('document-tracking.store'), $this->payload($this->type(), ['calendar_proposal_id' => $p->id]));
        $doc = Document::firstOrFail();

        $this->actingAs($me)->postJson(route('document-tracking.withdraw', $doc), ['reason' => 'Plans changed'])->assertOk();

        $this->assertSame('Cancelled', $doc->fresh()->overall_status);
        $this->assertSame('reverted', $p->fresh()->status);
        $this->assertSame('programmed', $a->fresh()->status);
        $this->assertSame(['2027-08-02'], $a->fresh()->dates()->pluck('date')->map->format('Y-m-d')->all());
        $this->actingAs($me)->postJson(route('document-tracking.withdraw', $doc), ['reason' => 'again'])->assertUnprocessable();
    }

    public function test_only_the_filer_or_an_admin_may_withdraw_and_never_a_completed_document(): void
    {
        $me = $this->staff();
        [, $p] = $this->settled($me);
        $this->actingAs($me)->postJson(route('document-tracking.store'), $this->payload($this->type(), ['calendar_proposal_id' => $p->id]));
        $doc = Document::firstOrFail();

        $this->actingAs($this->staff())->postJson(route('document-tracking.withdraw', $doc), ['reason' => 'x'])->assertForbidden();

        $doc->update(['overall_status' => 'Completed']);
        $this->actingAs($me)->postJson(route('document-tracking.withdraw', $doc), ['reason' => 'x'])->assertUnprocessable();
    }

    public function test_the_type_flag_can_be_toggled_and_reaches_the_filing_form(): void
    {
        $admin = $this->admin();
        $t = $this->type(false);

        $this->actingAs($admin)->put(route('document-tracking.types.update', $t), [
            'name' => 'Letter', 'code' => 'LTR', 'lead_time_hours' => 24, 'routing_type' => 'manual', 'applicable_to' => 'internal', 'is_active' => true, 'requires_calendar' => true,
        ])->assertRedirect();

        $this->assertTrue((bool) $t->fresh()->requires_calendar);
        $this->actingAs($admin)->get(route('document-tracking.index'))
            ->assertInertia(fn (Assert $page) => $page->where('documentTypes.0.requires_calendar', true));
    }

    public function test_the_document_page_shows_the_calendar_entry_and_who_may_withdraw(): void
    {
        $me = $this->admin();
        [, $p] = $this->settled($me);
        $this->actingAs($me)->postJson(route('document-tracking.store'), $this->payload($this->type(), ['calendar_proposal_id' => $p->id]));
        $doc = Document::firstOrFail();

        $this->actingAs($me)->get(route('document-tracking.show', $doc))
            ->assertInertia(fn (Assert $page) => $page->where('calendar.title', 'Science Fair')->where('calendar.dates', ['2027-08-16'])->where('calendar.can_withdraw', true));

        $plain = $this->type(false);
        $this->actingAs($me)->postJson(route('document-tracking.store'), $this->payload($plain, ['subject' => 'Plain']));
        $this->actingAs($me)->get(route('document-tracking.show', Document::where('subject', 'Plain')->firstOrFail()))
            ->assertInertia(fn (Assert $page) => $page->where('calendar', null));
    }

    public function test_withdrawing_is_refused_when_the_entry_changed_since_it_was_logged_unless_forced_by_planning(): void
    {
        $filer = $this->staff();
        [$a, $p] = $this->settled($filer);
        $this->actingAs($filer)->postJson(route('document-tracking.store'), $this->payload($this->type(), ['calendar_proposal_id' => $p->id]));
        $doc = Document::firstOrFail();

        // Planning edits the entry after the proposal was logged
        app(\App\Services\Planning\CalendarManageService::class)->update($a->fresh(), ['title' => 'Science Fair', 'kind' => 'activity', 'dates' => ['2027-08-20'], 'budget' => 12000], $this->admin());

        $this->actingAs($filer)->postJson(route('document-tracking.withdraw', $doc), ['reason' => 'x'])->assertUnprocessable()->assertJsonValidationErrors('proposal');
        $this->assertSame('In-Transit', $doc->fresh()->overall_status);

        $this->actingAs($this->admin())->postJson(route('document-tracking.withdraw', $doc), ['reason' => 'planning override'])->assertOk();
        $this->assertSame('programmed', $a->fresh()->status);
    }

    public function test_withdrawing_is_refused_when_the_old_dates_were_taken_meanwhile(): void
    {
        $filer = $this->staff();
        [$a, $p] = $this->settled($filer);
        $this->actingAs($filer)->postJson(route('document-tracking.store'), $this->payload($this->type(), ['calendar_proposal_id' => $p->id]));
        $doc = Document::firstOrFail();
        $squatter = CalendarActivity::create(['kind' => 'activity', 'title' => 'Squatter', 'status' => 'programmed', 'budget' => 1, 'budget_remaining' => 1, 'source' => 'planning']);
        $squatter->dates()->create(['date' => '2027-08-02']); // the entry's original date, vacated by the proposal

        $this->actingAs($filer)->postJson(route('document-tracking.withdraw', $doc), ['reason' => 'x'])->assertUnprocessable();
        $this->assertSame(['2027-08-16'], $a->fresh()->dates()->pluck('date')->map->format('Y-m-d')->all());
    }

    public function test_the_document_type_cannot_be_switched_to_or_from_a_calendar_type(): void
    {
        $me = $this->admin();
        $plain = $this->type(false);
        $calendar = $this->type();
        $this->actingAs($me)->postJson(route('document-tracking.store'), $this->payload($plain));
        $doc = Document::firstOrFail();
        $edit = fn ($typeId) => ['document_type_id' => $typeId, 'subject' => 'x', 'priority' => 'Normal', 'urgency' => 'Normal'];

        $this->actingAs($me)->putJson(route('document-tracking.update', $doc), $edit($calendar->id))->assertUnprocessable()->assertJsonValidationErrors('document_type_id');
        $this->assertSame($plain->id, (int) $doc->fresh()->document_type_id);

        // and an activity proposal can't be turned into some other type either
        [, $p] = $this->settled($me);
        $this->actingAs($me)->postJson(route('document-tracking.store'), $this->payload($calendar, ['calendar_proposal_id' => $p->id, 'subject' => 'Proposal']));
        $proposalDoc = Document::where('subject', 'Proposal')->firstOrFail();
        $this->actingAs($me)->putJson(route('document-tracking.update', $proposalDoc), $edit($plain->id))->assertUnprocessable()->assertJsonValidationErrors('document_type_id');

        // editing other details of the same type still works
        $this->actingAs($me)->putJson(route('document-tracking.update', $proposalDoc), $edit($calendar->id))->assertRedirect();
    }
}

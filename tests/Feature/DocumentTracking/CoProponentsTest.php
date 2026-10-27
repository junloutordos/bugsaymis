<?php

namespace Tests\Feature\DocumentTracking;

use App\Models\Document;
use App\Models\DocumentType;
use App\Models\Planning\CalendarActivity;
use App\Models\User;
use App\Notifications\RequestStatusNotification;
use App\Services\Planning\CalendarProposalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class CoProponentsTest extends TestCase
{
    use RefreshDatabase, BuildsApprovalChain;

    private function filedWithCo(): array
    {
        [$filer] = $this->filerWithChief();
        $this->holdersForAllRoles();
        $co = $this->user();
        $doc = $this->fileDocument($this->chainType(), $filer, ['co_proponent_ids' => [$co->id, $co->id, $filer->id]]);

        return [$filer, $co, $doc];
    }

    public function test_filing_attaches_co_proponents_without_the_filer_or_duplicates(): void
    {
        [, $co, $doc] = $this->filedWithCo();

        $this->assertSame([$co->id], $doc->coProponents()->pluck('users.id')->all());
    }

    public function test_only_active_employees_can_be_co_proponents_and_only_on_proposal_types(): void
    {
        [$filer] = $this->filerWithChief();
        $this->holdersForAllRoles();
        $type = $this->chainType();
        $student = $this->user(['account_type' => 'student']);
        $inactive = $this->user(['status' => 'inactive']);

        foreach ([$student, $inactive] as $bad) {
            $this->actingAs($filer)->postJson(route('document-tracking.store'), [
                'origin_type' => 'internal', 'document_type_id' => $type->id, 'subject' => 'x', 'priority' => 'Normal', 'urgency' => 'Normal', 'co_proponent_ids' => [$bad->id],
            ])->assertUnprocessable()->assertJsonValidationErrors('co_proponent_ids');
        }

        $memo = DocumentType::create(['name' => 'Memo', 'code' => 'M', 'lead_time_hours' => 24, 'routing_type' => 'manual', 'applicable_to' => 'internal']);
        $this->actingAs($filer)->postJson(route('document-tracking.store'), [
            'origin_type' => 'internal', 'document_type_id' => $memo->id, 'subject' => 'x', 'priority' => 'Normal', 'urgency' => 'Normal', 'co_proponent_ids' => [$this->user()->id],
        ])->assertUnprocessable()->assertJsonValidationErrors('co_proponent_ids');
        $this->assertSame(0, Document::count());
    }

    public function test_co_proponents_see_and_edit_the_document_but_strangers_cannot(): void
    {
        [, $co, $doc] = $this->filedWithCo();
        $stranger = $this->user();
        $edit = ['document_type_id' => $doc->document_type_id, 'subject' => 'Renamed by a co-proponent', 'priority' => 'Normal', 'urgency' => 'Normal'];

        $this->actingAs($co)->get(route('document-tracking.index'))->assertInertia(fn (Assert $p) => $p->where('documents.total', 1));
        $this->actingAs($co)->get(route('document-tracking.show', $doc))->assertOk();
        $this->actingAs($co)->put(route('document-tracking.update', $doc), $edit)->assertRedirect();
        $this->assertSame('Renamed by a co-proponent', $doc->fresh()->subject);

        $this->actingAs($stranger)->get(route('document-tracking.index'))->assertInertia(fn (Assert $p) => $p->where('documents.total', 0));
        $this->actingAs($stranger)->get(route('document-tracking.show', $doc))->assertForbidden();
        $this->actingAs($stranger)->putJson(route('document-tracking.update', $doc), $edit)->assertForbidden();
    }

    public function test_co_proponents_cannot_withdraw_the_proposal(): void
    {
        $co = $this->user();
        [, $doc] = $this->filedCalendarProposal([$co->id]);

        $this->actingAs($co)->postJson(route('document-tracking.withdraw', $doc), ['reason' => 'changed my mind'])->assertForbidden();
        $this->assertSame('In-Transit', $doc->fresh()->overall_status);
    }

    public function test_the_calendar_entry_is_shared_with_co_proponents_and_reverted_with_the_proposal(): void
    {
        $co = $this->user();
        $stranger = $this->user();
        [, $doc, $entry, , $chief] = $this->filedCalendarProposal([$co->id]);

        $this->assertSame([$co->id], $entry->fresh()->coProponents()->pluck('users.id')->all());
        $this->assertEquals(10000, $entry->fresh()->forUser($co)['budget']);
        $this->assertArrayNotHasKey('budget', $entry->fresh()->forUser($stranger));

        $this->actingAs($chief)->postJson(route('document-tracking.decide', $doc->routings()->where('receiver_id', $chief->id)->firstOrFail()), ['decision' => 'reject', 'confirm' => true, 'remarks' => 'Not this year'])->assertOk();

        $this->assertSame([], $entry->fresh()->coProponents()->pluck('users.id')->all());
    }

    public function test_a_co_proponent_is_told_when_they_are_added_to_a_proposal(): void
    {
        Notification::fake();
        Mail::fake();
        [$filer] = $this->filerWithChief();
        $this->holdersForAllRoles();
        $co = $this->user();
        $other = $this->user();

        $this->fileDocument($this->chainType(), $filer, ['co_proponent_ids' => [$co->id]]);

        Notification::assertSentTo($co, RequestStatusNotification::class);
        Notification::assertNotSentTo($other, RequestStatusNotification::class);
    }

    public function test_a_co_proponent_can_answer_a_date_change_request_for_the_shared_entry(): void
    {
        Notification::fake();
        Mail::fake();
        $owner = $this->user();
        $co = $this->user();
        $stranger = $this->user();
        $held = CalendarActivity::create(['kind' => 'activity', 'title' => 'Held', 'status' => 'programmed', 'budget' => 1, 'budget_remaining' => 1, 'source' => 'planning', 'proponent_id' => $owner->id]);
        $held->dates()->create(['date' => '2027-03-10']);
        $held->coProponents()->attach($co->id);
        $mine = CalendarActivity::create(['kind' => 'activity', 'title' => 'Mine', 'status' => 'programmed', 'budget' => 1, 'budget_remaining' => 1, 'source' => 'planning', 'proponent_id' => ($asker = $this->user())->id]);
        $mine->dates()->create(['date' => '2027-03-24']);
        $svc = app(CalendarProposalService::class);
        $p = $svc->start($asker, ['activity_id' => $mine->id, 'title' => 'Mine', 'budget' => 1]);
        $svc->selectDates($p, ['2027-03-10']);
        $request = \App\Models\Planning\CalendarDateChangeRequest::firstOrFail();

        Notification::assertSentTo($co, RequestStatusNotification::class);
        $rows = $this->actingAs($co)->getJson(route('planning.change-requests.index'))->assertOk()->json('requests');
        $this->assertCount(1, $rows);
        $this->actingAs($stranger)->postJson(route('planning.change-requests.respond', $request), ['accept' => false])->assertForbidden();
        $this->actingAs($co)->postJson(route('planning.change-requests.respond', $request), ['accept' => false])->assertOk();
    }

    public function test_closed_documents_cannot_be_edited_by_anyone(): void
    {
        [$filer, $co, $doc] = $this->filedWithCo();
        $admin = $this->holder('Administrator');
        $edit = ['document_type_id' => $doc->document_type_id, 'subject' => 'Edited after closing', 'priority' => 'Normal', 'urgency' => 'Normal'];

        foreach (['Rejected', 'Cancelled', 'Completed'] as $status) {
            Document::whereKey($doc->id)->update(['overall_status' => $status]);
            foreach ([$filer, $co, $admin] as $who) {
                $this->actingAs($who)->putJson(route('document-tracking.update', $doc), $edit)->assertUnprocessable();
            }
        }
        $this->assertNotSame('Edited after closing', $doc->fresh()->subject);
    }
}

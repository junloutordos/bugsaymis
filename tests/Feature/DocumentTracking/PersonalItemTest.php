<?php

namespace Tests\Feature\DocumentTracking;

use App\Mail\PersonalItemMail;
use App\Models\Document;
use App\Models\DocumentRouting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class PersonalItemTest extends TestCase
{
    use RefreshDatabase, BuildsApprovalChain;

    private function log(\App\Models\User $by, \App\Models\User $to, array $over = [])
    {
        return $this->actingAs($by)->post(route('document-tracking.store'), array_merge([
            'is_personal' => true, 'origin_type' => 'external',
            'personal_recipient_id' => $to->id, 'subject' => 'Parcel',
        ], $over));
    }

    public function test_records_logs_a_personal_item_closed_with_no_routing_scan_or_official_number(): void
    {
        Mail::fake();
        $records = $this->holder('Records');
        $ocd     = $this->holder('OCD');
        $emp     = $this->user();

        $this->log($records, $emp)->assertRedirect();

        $doc = Document::where('is_personal', true)->firstOrFail();
        $this->assertSame('Completed', $doc->overall_status);
        $this->assertSame($emp->id, (int) $doc->personal_recipient_id);
        $this->assertSame(0, DocumentRouting::count());
        $this->assertSame(0, $doc->attachments()->count());
        $this->assertSame('PERS-' . $doc->id, $doc->tracking_no);
        $this->assertDoesNotMatchRegularExpression('/^\d{4}-\d{2}-\d{4}$/', $doc->tracking_no);
        Mail::assertQueued(PersonalItemMail::class, fn ($m) => $m->hasTo($emp->email));
    }

    public function test_only_records_can_log_a_personal_item(): void
    {
        $emp = $this->user();
        $this->log($this->user(), $emp)->assertForbidden();
        $this->log($this->holder('OCD'), $emp)->assertForbidden();
        $this->assertSame(0, Document::count());
    }

    public function test_only_the_logger_the_recipient_and_document_admins_can_see_it(): void
    {
        Mail::fake();
        $records = $this->holder('Records');
        $emp     = $this->user();
        $this->log($records, $emp);
        $doc = Document::firstOrFail();

        $this->actingAs($emp)->get(route('document-tracking.show', $doc->id))->assertOk();
        $this->actingAs($records)->get(route('document-tracking.show', $doc->id))->assertOk();
        $this->actingAs($this->holder('OCD'))->get(route('document-tracking.show', $doc->id))->assertForbidden();
        $this->actingAs($this->holder('Records'))->get(route('document-tracking.show', $doc->id))->assertForbidden();
        $this->actingAs($this->user())->get(route('document-tracking.show', $doc->id))->assertForbidden();
    }

    public function test_the_item_lists_for_the_recipient_but_not_for_others(): void
    {
        Mail::fake();
        $emp = $this->user();
        $this->log($this->holder('Records'), $emp);

        $seen = fn ($u) => $this->actingAs($u)
            ->get(route('document-tracking.index', ['scope' => 'external', 'tab' => 'completed']))
            ->viewData('page')['props']['documents']['data'];

        $this->assertCount(1, $seen($emp));
        $this->assertTrue($seen($emp)[0]['is_personal']);
        $this->assertCount(0, $seen($this->holder('OCD')));
    }

    public function test_recipient_must_be_an_active_employee(): void
    {
        Mail::fake();
        $this->log($this->holder('Records'), $this->user(['status' => 'inactive']))
            ->assertSessionHasErrors('personal_recipient_id');
        $this->assertSame(0, Document::count());
    }

    public function test_a_normal_external_document_still_goes_to_ocd(): void
    {
        Mail::fake();
        $records = $this->holder('Records');
        $ocd     = $this->holder('OCD');
        $type    = \App\Models\DocumentType::create(['name' => 'Letter', 'code' => 'LTR', 'lead_time_hours' => 24, 'routing_type' => 'sequential', 'applicable_to' => 'external']);

        $this->actingAs($records)->post(route('document-tracking.store'), [
            'origin_type' => 'external', 'document_type_id' => $type->id, 'subject' => 'Memo',
            'priority' => 'Normal', 'urgency' => 'Normal', 'source_office' => 'DepEd',
        ])->assertRedirect();

        $doc = Document::where('subject', 'Memo')->firstOrFail();
        $this->assertFalse((bool) $doc->is_personal);
        $this->assertSame('ocd_review', $doc->routings()->first()->stage);
    }
}

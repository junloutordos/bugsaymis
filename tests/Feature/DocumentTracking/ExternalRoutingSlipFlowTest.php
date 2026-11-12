<?php

namespace Tests\Feature\DocumentTracking;

use App\Models\Document;
use App\Models\DocumentRouting;
use App\Mail\DocumentDispatchedMail;
use App\Models\DocumentOfficeDispatch;
use App\Models\DocumentType;
use App\Models\Office;
use App\Models\Role;
use App\Models\User;
use App\Services\GoogleDriveService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Mockery;
use Tests\TestCase;

class ExternalRoutingSlipFlowTest extends TestCase
{
    use RefreshDatabase;

    private int $driveSeq = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $drive = Mockery::mock(GoogleDriveService::class);
        $drive->shouldReceive('ensureDatedFolder')->andReturnArg(0);
        $drive->shouldReceive('uploadRaw')->andReturnUsing(function () {
            $id = 'gd' . (++$this->driveSeq);
            return ['file_id' => $id, 'link' => "https://drive.example/$id"];
        });
        $drive->shouldReceive('download')->andReturn(['content' => $this->pngBytes(), 'mimeType' => 'image/png']);
        $drive->shouldReceive('delete')->andReturnNull();
        $drive->shouldReceive('shareWithUser')->andReturnNull();
        $this->app->instance(GoogleDriveService::class, $drive);
    }

    private function pngBytes(): string
    {
        return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
    }

    private function pngUri(): string
    {
        return 'data:image/png;base64,' . base64_encode($this->pngBytes());
    }

    private function userWithRole(string $role): User
    {
        $user = User::factory()->create(['status' => 'active']);
        $user->roles()->attach(Role::firstOrCreate(['name' => $role])->id);
        return $user;
    }

    private function logExternal(User $records): Document
    {
        $type = DocumentType::firstOrCreate(['code' => 'LTR'], ['name' => 'Letter', 'lead_time_hours' => 24]);

        $this->actingAs($records)->post(route('document-tracking.store'), [
            'origin_type'      => 'external',
            'document_type_id' => $type->id,
            'subject'          => 'Request for endorsement',
            'priority'         => 'Normal',
            'urgency'          => 'Normal',
            'source_office'    => 'DOST-SEI',
        ])->assertSessionHasNoErrors();

        return Document::latest('id')->firstOrFail();
    }

    /** OCD only uploads the signed scan. */
    private function slipPayload(array $over = []): array
    {
        return array_merge([
            'scans' => [['base64' => $this->pngUri(), 'filename' => 'slip.png']],
        ], $over);
    }

    /** Records types what the OCD wrote on the slip. */
    private function annotationPayload(array $over = []): array
    {
        return array_merge([
            'actions'      => ['Action', 'Review'],
            'instructions' => 'Submit report by Friday.',
            'due_date'     => '2026-10-30',
        ], $over);
    }

    private function ocdRouting(Document $doc, User $ocd): DocumentRouting
    {
        return $doc->routings()->where('receiver_id', $ocd->id)->where('stage', 'ocd_review')->firstOrFail();
    }

    public function test_logged_external_documents_get_consecutive_legacy_style_numbers(): void
    {
        $records = $this->userWithRole('Records');

        $first  = $this->logExternal($records);
        $second = $this->logExternal($records);

        $prefix = now('Asia/Manila')->format('Y-m');
        $this->assertMatchesRegularExpression('/^' . $prefix . '-\d{4}$/', $first->tracking_no);
        $this->assertSame(
            (int) substr($first->tracking_no, -4) + 1,
            (int) substr($second->tracking_no, -4)
        );
    }

    public function test_external_log_routes_to_every_ocd_user_at_ocd_review_stage(): void
    {
        $records = $this->userWithRole('Records');
        $ocd1    = $this->userWithRole('OCD');
        $ocd2    = $this->userWithRole('OCD');

        $doc = $this->logExternal($records);

        $this->assertSame(2, $doc->routings()->where('stage', 'ocd_review')->where('status', 'Pending')->count());
        $this->assertNotNull($this->ocdRouting($doc, $ocd1));
        $this->assertNotNull($this->ocdRouting($doc, $ocd2));
    }

    public function test_ocd_cannot_forward_before_recording_the_slip_with_a_scan(): void
    {
        $records = $this->userWithRole('Records');
        $ocd     = $this->userWithRole('OCD');
        $doc     = $this->logExternal($records);

        $this->actingAs($ocd)
            ->post(route('document-tracking.review', $this->ocdRouting($doc, $ocd)->id), ['decision' => 'forward'])
            ->assertSessionHasErrors('forward_to');

        $this->assertSame('Pending', $this->ocdRouting($doc, $ocd)->status);
    }

    public function test_slip_scan_must_be_a_real_pdf_or_image(): void
    {
        $records = $this->userWithRole('Records');
        $ocd     = $this->userWithRole('OCD');
        $doc     = $this->logExternal($records);

        $this->actingAs($ocd)
            ->postJson(route('document-tracking.routing-slip.store', $doc->id), $this->slipPayload([
                'scans' => [['base64' => 'data:image/png;base64,' . base64_encode('<script>alert(1)</script>'), 'filename' => 'x.png']],
            ]))->assertStatus(422);

        $this->assertSame(0, $doc->routingSlips()->count());
    }

    public function test_only_a_current_holder_can_record_the_slip(): void
    {
        $records = $this->userWithRole('Records');
        $this->userWithRole('OCD');
        $doc     = $this->logExternal($records);
        $other   = $this->userWithRole('Faculty');

        $this->actingAs($other)
            ->postJson(route('document-tracking.routing-slip.store', $doc->id), $this->slipPayload())
            ->assertForbidden();
    }

    public function test_ocd_forward_goes_only_to_records_and_closes_other_ocd_steps(): void
    {
        $records = $this->userWithRole('Records');
        $ocd1    = $this->userWithRole('OCD');
        $ocd2    = $this->userWithRole('OCD');
        $bystand = $this->userWithRole('Faculty');
        $doc     = $this->logExternal($records);

        $this->actingAs($ocd1)->post(route('document-tracking.routing-slip.store', $doc->id), $this->slipPayload())
            ->assertSessionHasNoErrors();

        // forward_to pointing at a bystander must be ignored — target is always Records
        $this->actingAs($ocd1)->post(route('document-tracking.review', $this->ocdRouting($doc, $ocd1)->id), [
            'decision' => 'forward', 'forward_to' => $bystand->id,
        ])->assertSessionHasNoErrors();

        $doc->refresh();
        $next = $doc->routings()->where('stage', 'records_dispatch')->firstOrFail();
        $this->assertSame($records->id, $next->receiver_id);
        $this->assertSame($records->id, $doc->current_holder_id);
        $this->assertSame('Action Taken', $this->ocdRouting($doc, $ocd2)->status);
        $this->assertSame(0, $doc->routings()->where('receiver_id', $bystand->id)->count());
    }

    public function test_records_dispatches_to_many_and_document_completes_only_after_the_last_recipient(): void
    {
        $records = $this->userWithRole('Records');
        $ocd     = $this->userWithRole('OCD');
        $a       = $this->userWithRole('Faculty');
        $b       = $this->userWithRole('Faculty');
        $doc     = $this->logExternal($records);

        $this->actingAs($ocd)->post(route('document-tracking.routing-slip.store', $doc->id), $this->slipPayload());
        $this->actingAs($ocd)->post(route('document-tracking.review', $this->ocdRouting($doc, $ocd)->id), ['decision' => 'forward']);

        $dispatch = $doc->routings()->where('stage', 'records_dispatch')->firstOrFail();

        // the OCD's scan alone is not enough: Records must encode the annotations first
        $this->actingAs($records)->post(route('document-tracking.review', $dispatch->id), [
            'decision' => 'forward', 'forward_to_ids' => [$a->id],
        ])->assertSessionHasErrors('forward_to');
        $this->assertSame(0, $doc->routings()->where('stage', 'recipient')->count());

        $this->actingAs($records)->post(route('document-tracking.routing-slip.annotations', $doc->id), $this->annotationPayload())
            ->assertSessionHasNoErrors();

        // must pick at least one recipient
        $this->actingAs($records)->post(route('document-tracking.review', $dispatch->id), ['decision' => 'forward'])
            ->assertSessionHasErrors('forward_to_ids');

        $this->actingAs($records)->post(route('document-tracking.review', $dispatch->id), [
            'decision' => 'forward', 'forward_to_ids' => [$a->id, $b->id],
        ])->assertSessionHasNoErrors();

        $recips = $doc->routings()->where('stage', 'recipient')->get();
        $this->assertCount(2, $recips);
        $this->assertTrue($recips->every(fn($r) => $r->is_terminal && $r->status === 'Pending'));
        $this->assertStringContainsString('Action, Review', $recips->first()->instructions);
        $this->assertSame('2026-10-30', $recips->first()->due_at->toDateString());
        $this->assertSame(1, $doc->attachments()->where('kind', 'packet')->count());

        // recipient A completes — document stays open for B
        $this->actingAs($a)->post(route('document-tracking.review', $recips->firstWhere('receiver_id', $a->id)->id), [
            'decision' => 'complete',
        ])->assertSessionHasNoErrors();
        $this->assertNotSame('Completed', $doc->fresh()->overall_status);
        $this->assertSame('Pending', $recips->firstWhere('receiver_id', $b->id)->fresh()->status);

        // recipient B completes — document completes
        $this->actingAs($b)->post(route('document-tracking.review', $recips->firstWhere('receiver_id', $b->id)->id), [
            'decision' => 'complete',
        ])->assertSessionHasNoErrors();
        $this->assertSame('Completed', $doc->fresh()->overall_status);
    }

    public function test_recipient_sees_only_the_packet_while_records_sees_source_files(): void
    {
        $records = $this->userWithRole('Records');
        $ocd     = $this->userWithRole('OCD');
        $a       = $this->userWithRole('Faculty');
        $doc     = $this->logExternal($records);

        $this->actingAs($ocd)->post(route('document-tracking.routing-slip.store', $doc->id), $this->slipPayload());
        $this->actingAs($ocd)->post(route('document-tracking.review', $this->ocdRouting($doc, $ocd)->id), ['decision' => 'forward']);
        $dispatch = $doc->routings()->where('stage', 'records_dispatch')->firstOrFail();
        $this->actingAs($records)->post(route('document-tracking.routing-slip.annotations', $doc->id), $this->annotationPayload());
        $this->actingAs($records)->post(route('document-tracking.review', $dispatch->id), [
            'decision' => 'forward', 'forward_to_ids' => [$a->id],
        ]);

        $this->actingAs($a)->get(route('document-tracking.show', $doc->id))
            ->assertInertia(fn($p) => $p->has('document.attachments', 1)->where('document.attachments.0.kind', 'packet'));

        $this->actingAs($records)->get(route('document-tracking.show', $doc->id))
            ->assertInertia(fn($p) => $p->has('document.attachments', 2)); // slip scan + packet

        $slipAtt = $doc->attachments()->where('kind', 'routing_slip')->firstOrFail();
        $this->actingAs($a)->get(route('document-tracking.scan', [$doc->id, $slipAtt->id]))->assertForbidden();
    }

    public function test_ocd_uploads_the_scan_only_and_records_encodes_onto_the_same_slip(): void
    {
        $records = $this->userWithRole('Records');
        $ocd     = $this->userWithRole('OCD');
        $doc     = $this->logExternal($records);

        // OCD needs no actions or instructions
        $this->actingAs($ocd)->post(route('document-tracking.routing-slip.store', $doc->id), $this->slipPayload())
            ->assertSessionHasNoErrors();
        $this->actingAs($ocd)->post(route('document-tracking.review', $this->ocdRouting($doc, $ocd)->id), ['decision' => 'forward'])
            ->assertSessionHasNoErrors();

        // OCD can no longer encode (the dispatch step belongs to Records)
        $this->actingAs($ocd)->post(route('document-tracking.routing-slip.annotations', $doc->id), $this->annotationPayload())
            ->assertForbidden();

        $this->actingAs($records)->post(route('document-tracking.routing-slip.annotations', $doc->id), $this->annotationPayload(['instructions' => 'Records encoded']))
            ->assertSessionHasNoErrors();

        $slip = app(\App\Services\DocumentTracking\RoutingSlipService::class)->latestSlip($doc);
        $this->assertSame(1, $doc->routingSlips()->count());
        $this->assertSame($ocd->id, $slip->recorded_by);
        $this->assertSame($records->id, $slip->encoded_by);
        $this->assertSame('Records encoded', $slip->instructions);
        $this->assertSame(1, $slip->attachments()->count());
    }

    public function test_annotations_need_a_scan_and_some_content(): void
    {
        $records = $this->userWithRole('Records');
        $ocd     = $this->userWithRole('OCD');
        $doc     = $this->logExternal($records);

        $this->actingAs($ocd)->post(route('document-tracking.routing-slip.store', $doc->id), $this->slipPayload());
        $this->actingAs($ocd)->post(route('document-tracking.review', $this->ocdRouting($doc, $ocd)->id), ['decision' => 'forward']);

        $this->actingAs($records)->postJson(route('document-tracking.routing-slip.annotations', $doc->id), ['actions' => [], 'instructions' => ''])
            ->assertStatus(422)->assertJsonValidationErrors('actions');
    }

    public function test_records_cannot_encode_while_the_ocd_review_is_still_pending(): void
    {
        $records = $this->userWithRole('Records');
        $this->userWithRole('OCD');
        $doc     = $this->logExternal($records);

        $this->actingAs($records)->post(route('document-tracking.routing-slip.annotations', $doc->id), $this->annotationPayload())
            ->assertForbidden();
    }

    public function test_records_extra_scan_is_added_to_the_same_slip_and_the_packet(): void
    {
        $records = $this->userWithRole('Records');
        $ocd     = $this->userWithRole('OCD');
        $a       = $this->userWithRole('Faculty');
        $doc     = $this->logExternal($records);

        $this->actingAs($ocd)->post(route('document-tracking.routing-slip.store', $doc->id), $this->slipPayload());
        $this->actingAs($ocd)->post(route('document-tracking.review', $this->ocdRouting($doc, $ocd)->id), ['decision' => 'forward']);
        $this->actingAs($records)->post(route('document-tracking.routing-slip.store', $doc->id), $this->slipPayload())
            ->assertSessionHasNoErrors();

        $this->assertSame(1, $doc->routingSlips()->count());
        $this->assertSame(2, $doc->routingSlips()->first()->attachments()->count());
    }

    public function test_a_slip_already_typed_by_ocd_before_this_change_can_still_be_dispatched(): void
    {
        $records = $this->userWithRole('Records');
        $ocd     = $this->userWithRole('OCD');
        $a       = $this->userWithRole('Faculty');
        $doc     = $this->logExternal($records);

        $this->actingAs($ocd)->post(route('document-tracking.routing-slip.store', $doc->id), $this->slipPayload());
        $doc->routingSlips()->first()->update(['actions' => ['Review'], 'instructions' => 'Typed by OCD']);
        $this->actingAs($ocd)->post(route('document-tracking.review', $this->ocdRouting($doc, $ocd)->id), ['decision' => 'forward']);

        $dispatch = $doc->routings()->where('stage', 'records_dispatch')->firstOrFail();
        $this->actingAs($records)->post(route('document-tracking.review', $dispatch->id), [
            'decision' => 'forward', 'forward_to_ids' => [$a->id],
        ])->assertSessionHasNoErrors();

        $this->assertSame(1, $doc->routings()->where('stage', 'recipient')->count());
    }

    public function test_blank_routing_slip_form_renders_as_pdf(): void
    {
        $records = $this->userWithRole('Records');
        $this->userWithRole('OCD');
        $doc     = $this->logExternal($records);

        $res = $this->actingAs($records)->get(route('document-tracking.routing-slip.pdf', $doc->id));
        $res->assertOk();
        $this->assertSame('application/pdf', $res->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF', $res->getContent());
    }

    public function test_legacy_external_routing_without_stage_keeps_free_forwarding(): void
    {
        $records = $this->userWithRole('Records');
        $ocd     = $this->userWithRole('OCD');
        $emp     = $this->userWithRole('Faculty');
        $doc     = $this->logExternal($records);
        $legacy = $this->ocdRouting($doc, $ocd);
        $legacy->update(['stage' => null]);

        $this->actingAs($ocd)->post(route('document-tracking.review', $legacy->id), [
            'decision' => 'forward', 'forward_to' => $emp->id,
        ])->assertSessionHasNoErrors();

        $this->assertSame(1, $doc->routings()->where('receiver_id', $emp->id)->count());
    }

    // ── Dispatch to offices (email only) and the slip-derived email subject ─────

    private function atDispatch(User $records, User $ocd, ?Document $doc = null): Document
    {
        $doc ??= $this->logExternal($records);
        $this->actingAs($ocd)->post(route('document-tracking.routing-slip.store', $doc->id), $this->slipPayload());
        $this->actingAs($ocd)->post(route('document-tracking.review', $this->ocdRouting($doc, $ocd)->id), ['decision' => 'forward']);
        return $doc;
    }

    private function dispatchRouting(Document $doc): DocumentRouting
    {
        return $doc->routings()->where('stage', 'records_dispatch')->firstOrFail();
    }

    private function slipFields(array $over = []): array
    {
        return array_merge(['slip_actions' => ['Action'], 'slip_instructions' => 'Submit report by Friday.', 'slip_due_date' => '2026-10-30'], $over);
    }

    public function test_email_subject_is_the_ticked_actions_then_the_document_subject(): void
    {
        $records = $this->userWithRole('Records');
        $ocd     = $this->userWithRole('OCD');
        $doc     = $this->atDispatch($records, $ocd);
        $slips   = app(\App\Services\DocumentTracking\RoutingSlipService::class);

        $this->actingAs($records)->post(route('document-tracking.routing-slip.annotations', $doc->id), $this->annotationPayload(['actions' => ['Action']]));
        $this->assertSame('FOR ACTION - Request for endorsement', $slips->dispatchSubject($doc));

        $this->actingAs($records)->post(route('document-tracking.routing-slip.annotations', $doc->id), $this->annotationPayload(['actions' => ['Review', 'Comment']]));
        $this->assertSame('FOR COMMENT, REVIEW - Request for endorsement', $slips->dispatchSubject($doc));

        // only instructions typed: falls back to FOR ACTION
        $this->actingAs($records)->post(route('document-tracking.routing-slip.annotations', $doc->id), $this->annotationPayload(['actions' => [], 'instructions' => 'See me']));
        $this->assertSame('FOR ACTION - Request for endorsement', $slips->dispatchSubject($doc));
    }

    public function test_dispatch_tells_the_receivers_unit_head_and_shows_the_dispatcher_a_summary(): void
    {
        Mail::fake();
        $records = $this->userWithRole('Records');
        $ocd     = $this->userWithRole('OCD');
        $head    = $this->userWithRole('Faculty');
        $office  = Office::create(['name' => 'Library Unit', 'email' => 'lib@pshs.test', 'unit_head' => $head->id]);
        $a       = $this->userWithRole('Faculty');
        User::whereKey($a->id)->update(['office_id' => $office->id]);
        $doc     = $this->atDispatch($records, $ocd);

        $response = $this->actingAs($records)->post(route('document-tracking.review', $this->dispatchRouting($doc)->id), array_merge([
            'decision' => 'forward', 'forward_to_ids' => [$a->id],
        ], $this->slipFields()));

        $response->assertSessionHas('success', fn ($m) => str_contains($m, 'Dispatched to 1 recipient') && str_contains($m, 'emails queued'));
        $this->assertSame(1, $head->notifications()->count());
        $this->assertStringContainsString($a->name, json_encode($head->notifications()->first()->data));
        // the dispatcher and the receiver are not "unit heads" to be told
        $this->assertSame(0, $records->notifications()->where('data', 'like', '%dispatched to your unit%')->count());
    }

    public function test_dispatch_does_not_tell_a_unit_head_who_is_themselves_a_recipient(): void
    {
        Mail::fake();
        $records = $this->userWithRole('Records');
        $ocd     = $this->userWithRole('OCD');
        $head    = $this->userWithRole('Faculty');
        $office  = Office::create(['name' => 'Library Unit', 'email' => 'lib@pshs.test', 'unit_head' => $head->id]);
        User::whereKey($head->id)->update(['office_id' => $office->id]);
        $doc     = $this->atDispatch($records, $ocd);

        $this->actingAs($records)->post(route('document-tracking.review', $this->dispatchRouting($doc)->id), array_merge([
            'decision' => 'forward', 'forward_to_ids' => [$head->id],
        ], $this->slipFields()));

        // the head already got the routed notification; no second "your unit" FYI
        $this->assertSame(0, $head->notifications()->where('data', 'like', '%dispatched to your unit%')->count());
    }

    public function test_dispatch_form_saves_the_annotations_and_emails_employees_with_the_slip_subject(): void
    {
        Mail::fake();
        $records = $this->userWithRole('Records');
        $ocd     = $this->userWithRole('OCD');
        $a       = $this->userWithRole('Faculty');
        $doc     = $this->atDispatch($records, $ocd);

        $this->actingAs($records)->post(route('document-tracking.review', $this->dispatchRouting($doc)->id), array_merge([
            'decision' => 'forward', 'forward_to_ids' => [$a->id],
        ], $this->slipFields(['slip_actions' => ['Review', 'Comment']])))->assertSessionHasNoErrors();

        $slip = $doc->routingSlips()->first();
        $this->assertSame(['Comment', 'Review'], $slip->actions);   // stored in the slip's own order
        $this->assertSame($records->id, $slip->encoded_by);

        Mail::assertSent(DocumentDispatchedMail::class, function (DocumentDispatchedMail $m) use ($a) {
            $m->build();
            return $m->hasTo($a->email) && $m->subject === 'FOR COMMENT, REVIEW - Request for endorsement';
        });
    }

    public function test_dispatch_to_offices_only_emails_the_office_with_the_packet_and_closes_the_document(): void
    {
        Mail::fake();
        $records = $this->userWithRole('Records');
        $ocd     = $this->userWithRole('OCD');
        $library = Office::create(['name' => 'Library Unit', 'email' => 'library@pshs.test']);
        $doc     = $this->atDispatch($records, $ocd);

        $this->actingAs($records)->post(route('document-tracking.review', $this->dispatchRouting($doc)->id), array_merge([
            'decision' => 'forward', 'forward_to_office_ids' => [$library->id],
        ], $this->slipFields()))->assertSessionHasNoErrors();

        $doc->refresh();
        $this->assertSame('Completed', $doc->overall_status);
        $this->assertNull($doc->current_holder_id);
        $this->assertSame(0, $doc->routings()->where('stage', 'recipient')->count());
        $this->assertSame(1, $doc->attachments()->where('kind', 'packet')->count());

        $log = DocumentOfficeDispatch::where('document_id', $doc->id)->firstOrFail();
        $this->assertSame('Library Unit', $log->office_name);
        $this->assertSame('library@pshs.test', $log->email);
        $this->assertSame($records->id, $log->sent_by);

        Mail::assertSent(DocumentDispatchedMail::class, function (DocumentDispatchedMail $m) {
            $m->build();
            return $m->hasTo('library@pshs.test')
                && $m->subject === 'FOR ACTION - Request for endorsement'
                && count($m->rawAttachments) === 1
                && $m->rawAttachments[0]['name'] === $this->packetName($m->document);
        });
    }

    private function packetName(Document $doc): string
    {
        return $doc->tracking_no . ' Routing Packet.pdf';
    }

    public function test_confidential_documents_are_not_attached_to_the_office_email(): void
    {
        Mail::fake();
        $records = $this->userWithRole('Records');
        $ocd     = $this->userWithRole('OCD');
        $library = Office::create(['name' => 'Library Unit', 'email' => 'library@pshs.test']);
        $doc     = $this->atDispatch($records, $ocd);
        $doc->update(['is_confidential' => true]);

        $this->actingAs($records)->post(route('document-tracking.review', $this->dispatchRouting($doc)->id), array_merge([
            'decision' => 'forward', 'forward_to_office_ids' => [$library->id],
        ], $this->slipFields()))->assertSessionHasNoErrors();

        Mail::assertSent(DocumentDispatchedMail::class, function (DocumentDispatchedMail $m) {
            $html = $m->render();
            return count($m->rawAttachments) === 0 && str_contains($html, 'Confidential document');
        });
    }

    public function test_an_office_without_an_email_cannot_be_picked(): void
    {
        Mail::fake();
        $records = $this->userWithRole('Records');
        $ocd     = $this->userWithRole('OCD');
        $nomail  = Office::create(['name' => 'Silent Unit']);
        $doc     = $this->atDispatch($records, $ocd);

        $this->actingAs($records)->post(route('document-tracking.review', $this->dispatchRouting($doc)->id), array_merge([
            'decision' => 'forward', 'forward_to_office_ids' => [$nomail->id],
        ], $this->slipFields()))->assertSessionHasErrors('forward_to_office_ids');

        $this->assertSame('In-Transit', $doc->fresh()->overall_status);
        $this->assertSame(0, DocumentOfficeDispatch::count());
        Mail::assertNotSent(DocumentDispatchedMail::class);
    }

    public function test_mixed_dispatch_keeps_the_document_open_for_the_employee_and_logs_the_office(): void
    {
        Mail::fake();
        $records = $this->userWithRole('Records');
        $ocd     = $this->userWithRole('OCD');
        $a       = $this->userWithRole('Faculty');
        $library = Office::create(['name' => 'Library Unit', 'email' => 'library@pshs.test']);
        $doc     = $this->atDispatch($records, $ocd);

        $this->actingAs($records)->post(route('document-tracking.review', $this->dispatchRouting($doc)->id), array_merge([
            'decision' => 'forward', 'forward_to_ids' => [$a->id], 'forward_to_office_ids' => [$library->id],
        ], $this->slipFields()))->assertSessionHasNoErrors();

        $this->assertSame('In-Transit', $doc->fresh()->overall_status);
        $this->assertSame(1, $doc->routings()->where('stage', 'recipient')->count());
        $this->assertSame(1, DocumentOfficeDispatch::where('document_id', $doc->id)->count());
        Mail::assertSent(DocumentDispatchedMail::class, 2);
    }

    public function test_records_can_resend_an_office_email_using_the_corrected_address(): void
    {
        Mail::fake();
        $records = $this->userWithRole('Records');
        $ocd     = $this->userWithRole('OCD');
        $library = Office::create(['name' => 'Library Unit', 'email' => 'old@pshs.test']);
        $doc     = $this->atDispatch($records, $ocd);
        $this->actingAs($records)->post(route('document-tracking.review', $this->dispatchRouting($doc)->id), array_merge([
            'decision' => 'forward', 'forward_to_office_ids' => [$library->id],
        ], $this->slipFields()));
        $log = DocumentOfficeDispatch::firstOrFail();

        $library->update(['email' => 'new@pshs.test']);
        $this->actingAs($records)->post(route('document-tracking.office-dispatch.resend', [$doc->id, $log->id]))->assertSessionHasNoErrors();

        // A resend reuses the row, so its status/address reflect the latest attempt.
        $this->assertSame(1, DocumentOfficeDispatch::count());
        $this->assertSame('new@pshs.test', $log->fresh()->email);
        $this->assertSame('sent', $log->fresh()->email_status);
        Mail::assertSent(DocumentDispatchedMail::class, fn (DocumentDispatchedMail $m) => $m->hasTo('new@pshs.test'));

        $this->actingAs($this->userWithRole('Faculty'))->post(route('document-tracking.office-dispatch.resend', [$doc->id, $log->id]))->assertForbidden();
    }

    public function test_administrator_can_save_an_office_email_and_it_must_be_valid(): void
    {
        $admin    = $this->userWithRole('Administrator');
        $division = \App\Models\Division::factory()->create();
        $office   = Office::create(['name' => 'Library Unit', 'division_id' => $division->id]);
        $payload  = ['name' => 'Library Unit', 'division_id' => $division->id];

        $this->actingAs($admin)->put(route('offices.update', $office->id), $payload + ['email' => 'not-an-email'])
            ->assertSessionHasErrors('email');

        $this->actingAs($admin)->put(route('offices.update', $office->id), $payload + ['email' => 'library@pshs.test'])
            ->assertSessionHasNoErrors();
        $this->assertSame('library@pshs.test', $office->fresh()->email);

        $this->actingAs($admin)->put(route('offices.update', $office->id), $payload + ['email' => ''])->assertSessionHasNoErrors();
        $this->assertNull($office->fresh()->email);
    }

    // ── OCD can correct the uploaded scan ───────────────────────────────────────

    public function test_ocd_can_replace_the_scan_before_returning_and_even_after_until_dispatch(): void
    {
        $records = $this->userWithRole('Records');
        $ocd     = $this->userWithRole('OCD');
        $a       = $this->userWithRole('Faculty');
        $doc     = $this->logExternal($records);

        $this->actingAs($ocd)->post(route('document-tracking.routing-slip.store', $doc->id), $this->slipPayload(['scans' => [
            ['base64' => $this->pngUri(), 'filename' => 'wrong-1.png'], ['base64' => $this->pngUri(), 'filename' => 'wrong-2.png'],
        ]]))->assertSessionHasNoErrors();
        $this->assertSame(2, $doc->routingSlips()->first()->attachments()->count());

        // replace swaps the earlier files for the new one on the same slip
        $this->actingAs($ocd)->post(route('document-tracking.routing-slip.store', $doc->id), $this->slipPayload(['replace' => true, 'scans' => [
            ['base64' => $this->pngUri(), 'filename' => 'right.png'],
        ]]))->assertSessionHasNoErrors();
        $this->assertSame(1, $doc->routingSlips()->count());
        $this->assertSame(['right.png'], $doc->routingSlips()->first()->attachments()->pluck('file_name')->all());

        // OCD returns it to Records, then notices another mistake: still allowed until Records dispatches
        $this->actingAs($ocd)->post(route('document-tracking.review', $this->ocdRouting($doc, $ocd)->id), ['decision' => 'forward']);
        $this->actingAs($ocd)->post(route('document-tracking.routing-slip.store', $doc->id), $this->slipPayload(['replace' => true, 'scans' => [
            ['base64' => $this->pngUri(), 'filename' => 'final.png'],
        ]]))->assertSessionHasNoErrors();
        $this->assertSame(['final.png'], $doc->routingSlips()->first()->attachments()->pluck('file_name')->all());

        $this->actingAs($ocd)->get(route('document-tracking.show', $doc->id))
            ->assertInertia(fn ($p) => $p->where('canReplaceSlipScan', true));

        // an unrelated user cannot
        $this->actingAs($this->userWithRole('Faculty'))->post(route('document-tracking.routing-slip.store', $doc->id), $this->slipPayload(['replace' => true]))->assertForbidden();

        // once Records dispatches, the scan is locked for the OCD
        $this->actingAs($records)->post(route('document-tracking.review', $this->dispatchRouting($doc)->id), array_merge([
            'decision' => 'forward', 'forward_to_ids' => [$a->id],
        ], $this->slipFields()))->assertSessionHasNoErrors();
        $this->actingAs($ocd)->post(route('document-tracking.routing-slip.store', $doc->id), $this->slipPayload(['replace' => true]))->assertForbidden();
    }
}

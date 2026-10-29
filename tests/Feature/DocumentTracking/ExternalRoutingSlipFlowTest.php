<?php

namespace Tests\Feature\DocumentTracking;

use App\Models\Document;
use App\Models\DocumentRouting;
use App\Models\DocumentType;
use App\Models\Role;
use App\Models\User;
use App\Services\GoogleDriveService;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
}

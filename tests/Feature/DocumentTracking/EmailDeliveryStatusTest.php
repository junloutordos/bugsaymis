<?php

namespace Tests\Feature\DocumentTracking;

use App\Jobs\DocumentTracking\SendDocumentEmail;
use App\Mail\DocumentDispatchedMail;
use App\Mail\DocumentRoutedMail;
use App\Models\Document;
use App\Models\DocumentOfficeDispatch;
use App\Models\DocumentRouting;
use App\Models\DocumentType;
use App\Models\Role;
use App\Models\User;
use App\Services\DocumentTracking\DocumentMailer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** SWR-2026-0049: Records can see whether each routed/dispatched email went out, and resend the ones that did not. */
class EmailDeliveryStatusTest extends TestCase
{
    use RefreshDatabase;

    private DocumentType $type;

    protected function setUp(): void
    {
        parent::setUp();
        $this->type = DocumentType::create(['name' => 'Letter', 'code' => 'LTR', 'lead_time_hours' => 24]);
    }

    private function user(string $role, array $over = []): User
    {
        $u = User::factory()->create(['status' => 'active'] + $over);
        $u->roles()->attach(Role::firstOrCreate(['name' => $role])->id);

        return $u;
    }

    private function routed(User $from, User $to, string $stage = 'recipient', string $status = 'Pending'): DocumentRouting
    {
        $doc = Document::create([
            'tracking_no' => 'T-'.uniqid(), 'subject' => 'S', 'origin_type' => 'external', 'document_type_id' => $this->type->id,
            'priority' => 'Normal', 'urgency' => 'Normal', 'overall_status' => 'In-Transit',
            'created_by' => $from->id, 'date_received' => now()->toDateString(),
        ]);

        return DocumentRouting::create([
            'document_id' => $doc->id, 'sequence' => 1, 'sender_id' => $from->id, 'receiver_id' => $to->id,
            'status' => $status, 'stage' => $stage,
        ]);
    }

    public function test_queuing_marks_the_step_pending_and_the_job_marks_it_sent(): void
    {
        Mail::fake();
        $records = $this->user('Records');
        $routing = $this->routed($records, $this->user('Faculty'));

        app(DocumentMailer::class)->toRouting($routing, new DocumentRoutedMail($routing->fresh(), 'forwarded'));

        // sync queue: the job already ran
        $this->assertSame('sent', $routing->fresh()->email_status);
        $this->assertNotNull($routing->fresh()->emailed_at);
        Mail::assertSent(DocumentRoutedMail::class);
    }

    public function test_pending_until_the_worker_runs_the_job(): void
    {
        Queue::fake();
        $routing = $this->routed($this->user('Records'), $this->user('Faculty'));

        app(DocumentMailer::class)->toRouting($routing, new DocumentRoutedMail($routing->fresh(), 'forwarded'));

        $this->assertSame('pending', $routing->fresh()->email_status);
        Queue::assertPushed(SendDocumentEmail::class);
    }

    public function test_a_recipient_without_an_email_is_marked_skipped_and_nothing_is_queued(): void
    {
        Queue::fake();
        $routing = $this->routed($this->user('Records'), $this->user('Faculty', ['email' => '']));

        app(DocumentMailer::class)->toRouting($routing, new DocumentRoutedMail($routing->fresh(), 'forwarded'));

        $this->assertSame('skipped', $routing->fresh()->email_status);
        Queue::assertNothingPushed();
    }

    public function test_a_job_that_gives_up_records_the_failure_reason(): void
    {
        $routing = $this->routed($this->user('Records'), $this->user('Faculty'));
        $job = new SendDocumentEmail(new DocumentRoutedMail($routing->fresh(), 'forwarded'), 'a@b.test', DocumentRouting::class, $routing->id);

        $job->failed(new \RuntimeException('451 4.4.2 Timeout waiting for data from client.'));

        $this->assertSame('failed', $routing->fresh()->email_status);
        $this->assertStringContainsString('Timeout waiting for data', $routing->fresh()->email_error);
    }

    public function test_records_can_resend_a_failed_step_and_others_cannot(): void
    {
        Mail::fake();
        $records = $this->user('Records');
        $routing = $this->routed($records, $this->user('Faculty'));
        $routing->update(['email_status' => 'failed', 'email_error' => 'x']);

        $this->actingAs($this->user('Faculty'))->post(route('document-tracking.resend-email', $routing->id))->assertForbidden();
        $this->assertSame('failed', $routing->fresh()->email_status);

        $this->actingAs($records)->post(route('document-tracking.resend-email', $routing->id))->assertSessionHas('success');
        $this->assertSame('sent', $routing->fresh()->email_status);
        $this->assertNull($routing->fresh()->email_error);
        Mail::assertSent(DocumentDispatchedMail::class);   // a 'recipient' step is re-sent as a dispatch email
    }

    public function test_a_step_that_has_not_been_reached_cannot_be_resent(): void
    {
        $records = $this->user('Records');
        $routing = $this->routed($records, $this->user('Faculty'), 'recipient', 'Queued');

        $this->actingAs($records)->post(route('document-tracking.resend-email', $routing->id))->assertStatus(422);
    }

    public function test_resend_unsent_requeues_only_failed_and_pending_rows(): void
    {
        Mail::fake();
        $records = $this->user('Records');
        $failed = $this->routed($records, $this->user('Faculty'));
        $failed->update(['email_status' => 'failed']);
        $doc = $failed->document;
        $ok = DocumentRouting::create(['document_id' => $doc->id, 'sequence' => 2, 'sender_id' => $records->id, 'receiver_id' => $this->user('Faculty')->id, 'status' => 'Pending', 'stage' => 'recipient', 'email_status' => 'sent']);
        $office = DocumentOfficeDispatch::create(['document_id' => $doc->id, 'office_name' => 'Library', 'email' => 'lib@x.test', 'sent_by' => $records->id, 'sent_at' => now(), 'email_status' => 'failed']);

        $this->actingAs($records)->post(route('document-tracking.resend-unsent-emails', $doc->id))->assertSessionHas('success');

        $this->assertSame('sent', $failed->fresh()->email_status);
        $this->assertSame('sent', $office->fresh()->email_status);
        Mail::assertSent(DocumentDispatchedMail::class, 2);   // the failed person + the failed office, not the one already sent
    }

    public function test_only_records_and_admins_receive_the_email_status_fields(): void
    {
        $records = $this->user('Records');
        $faculty = $this->user('Faculty');
        $routing = $this->routed($records, $faculty);
        $routing->update(['email_status' => 'failed', 'email_error' => 'SMTP secret detail']);
        $docId = $routing->document_id;

        $this->actingAs($records)->get(route('document-tracking.show', $docId))->assertInertia(fn (Assert $p) => $p
            ->where('canResendEmail', true)
            ->where('document.routings.0.email_status', 'failed')
            ->where('document.routings.0.email_error', 'SMTP secret detail'));

        $this->actingAs($faculty)->get(route('document-tracking.show', $docId))->assertInertia(fn (Assert $p) => $p
            ->where('canResendEmail', false)
            ->missing('document.routings.0.email_status')
            ->missing('document.routings.0.email_error'));
    }
}

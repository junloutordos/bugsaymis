<?php

namespace Tests\Feature\DocumentTracking;

use App\Jobs\GrantDocumentDriveAccess;
use App\Mail\DocumentDispatchedMail;
use App\Models\Document;
use App\Models\DocumentAttachment;
use App\Models\DocumentType;
use App\Models\Role;
use App\Models\User;
use App\Services\GoogleDriveService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Mail;
use Mockery;
use Tests\TestCase;

class DriveAccessGrantTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, array{0: string, 1: string}> fileId, email */
    private array $shared = [];

    private int $seq = 0;

    private bool $shareFails = false;

    protected function setUp(): void
    {
        parent::setUp();

        $drive = Mockery::mock(GoogleDriveService::class);
        $drive->shouldReceive('ensureDatedFolder')->andReturnArg(0);
        $drive->shouldReceive('uploadRaw')->andReturnUsing(function () {
            $id = 'gd' . (++$this->seq);
            return ['file_id' => $id, 'link' => "https://drive.example/$id"];
        });
        $drive->shouldReceive('download')->andReturn(['content' => $this->png(), 'mimeType' => 'image/png']);
        $drive->shouldReceive('delete')->andReturnNull();
        $drive->shouldReceive('shareWithUser')->andReturnUsing(function (string $fileId, string $email, string $role = 'reader') {
            if ($this->shareFails) {
                throw new \RuntimeException('Drive refused');
            }
            $this->assertSame('reader', $role);
            $this->shared[] = [$fileId, $email];
        });
        $this->app->instance(GoogleDriveService::class, $drive);
    }

    private function png(): string
    {
        return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
    }

    private function userWithRole(string $role): User
    {
        $user = User::factory()->create(['status' => 'active']);
        $user->roles()->attach(Role::firstOrCreate(['name' => $role])->id);
        return $user;
    }

    /** Logs an external doc and runs it through OCD to the dispatch step; returns [doc, records]. */
    private function atDispatch(): array
    {
        $records = $this->userWithRole('Records');
        $ocd     = $this->userWithRole('OCD');
        $type    = DocumentType::firstOrCreate(['code' => 'LTR'], ['name' => 'Letter', 'lead_time_hours' => 24]);

        $this->actingAs($records)->post(route('document-tracking.store'), [
            'origin_type' => 'external', 'document_type_id' => $type->id, 'subject' => 'Request',
            'priority' => 'Normal', 'urgency' => 'Normal', 'source_office' => 'DOST',
            'scan_base64' => 'data:image/png;base64,' . base64_encode($this->png()), 'scan_filename' => 'orig.png', 'scan_mime' => 'image/png',
        ])->assertSessionHasNoErrors();
        $doc = Document::latest('id')->firstOrFail();

        $this->actingAs($ocd)->post(route('document-tracking.routing-slip.store', $doc->id), [
            'scans' => [['base64' => 'data:image/png;base64,' . base64_encode($this->png()), 'filename' => 'slip.png']],
        ]);
        $this->actingAs($ocd)->post(route('document-tracking.review', $doc->routings()->where('receiver_id', $ocd->id)->firstOrFail()->id), ['decision' => 'forward']);
        $this->actingAs($records)->post(route('document-tracking.routing-slip.annotations', $doc->id), [
            'actions' => ['Action'], 'instructions' => 'Do it', 'due_date' => '2026-10-30',
        ]);

        return [$doc, $records];
    }

    private function dispatchTo(Document $doc, User $records, array $ids): void
    {
        $this->actingAs($records)->post(route('document-tracking.review', $doc->routings()->where('stage', 'records_dispatch')->firstOrFail()->id), [
            'decision' => 'forward', 'forward_to_ids' => $ids,
        ])->assertSessionHasNoErrors();
    }

    public function test_dispatch_shares_the_packet_with_each_recipients_official_email(): void
    {
        [$doc, $records] = $this->atDispatch();
        $a = $this->userWithRole('Faculty');
        $b = $this->userWithRole('Faculty');

        $this->dispatchTo($doc, $records, [$a->id, $b->id]);

        $packet = $doc->attachments()->where('kind', 'packet')->firstOrFail();
        $this->assertContains([$packet->gdrive_file_id, $a->email], $this->shared);
        $this->assertContains([$packet->gdrive_file_id, $b->email], $this->shared);

        // recipients get the packet only, never the source scan or the slip scan
        $source = $doc->attachments()->where('kind', 'scan')->firstOrFail();
        $this->assertNotContains([$source->gdrive_file_id, $a->email], $this->shared);
        $this->assertCount(2, $this->shared);
    }

    public function test_one_job_is_queued_per_recipient_and_only_for_external_documents(): void
    {
        [$doc, $records] = $this->atDispatch();
        $a = $this->userWithRole('Faculty');
        $b = $this->userWithRole('Faculty');

        Bus::fake([GrantDocumentDriveAccess::class]);
        $this->dispatchTo($doc, $records, [$a->id, $b->id]);

        Bus::assertDispatchedTimes(GrantDocumentDriveAccess::class, 2);
        Bus::assertDispatched(GrantDocumentDriveAccess::class, fn($j) => $j->documentId === $doc->id && $j->userId === $a->id);
    }

    public function test_a_drive_failure_never_blocks_the_dispatch(): void
    {
        [$doc, $records] = $this->atDispatch();
        $a = $this->userWithRole('Faculty');
        $this->shareFails = true;

        $this->dispatchTo($doc, $records, [$a->id]);

        $this->assertSame('In-Transit', $doc->fresh()->overall_status);
        $this->assertTrue($doc->routings()->where('receiver_id', $a->id)->exists());
    }

    public function test_legacy_imports_are_never_shared(): void
    {
        [$doc] = $this->atDispatch();
        $doc->forceFill(['legacy_route_id' => 99])->save();
        $user = $this->userWithRole('Faculty');

        $this->assertSame(0, app(\App\Services\DocumentTracking\DocumentDriveAccess::class)->grant($doc->fresh(), $user));
        $this->assertSame([], $this->shared);
    }

    public function test_only_active_official_accounts_are_ever_shared_with(): void
    {
        [$doc] = $this->atDispatch();
        $access = app(\App\Services\DocumentTracking\DocumentDriveAccess::class);

        $outside  = $this->userWithRole('Faculty');
        $outside->forceFill(['email' => 'someone@gmail.com'])->save();
        $pending  = $this->userWithRole('Faculty');
        $pending->forceFill(['email' => 'pending-abc@crc.pshs.edu.ph'])->save();
        $inactive = $this->userWithRole('Faculty');
        $inactive->forceFill(['email' => 'gone@crc.pshs.edu.ph', 'status' => 'inactive'])->save();

        foreach ([$outside, $pending, $inactive] as $u) {
            $this->assertSame(0, $access->grant($doc, $u));
        }
        $this->assertSame([], $this->shared);
    }

    public function test_dispatch_email_carries_a_drive_link_to_the_packet(): void
    {
        Mail::fake();
        [$doc, $records] = $this->atDispatch();
        $a = $this->userWithRole('Faculty');

        $this->dispatchTo($doc, $records, [$a->id]);

        $packet = $doc->attachments()->where('kind', 'packet')->firstOrFail();
        Mail::assertQueued(DocumentDispatchedMail::class, function (DocumentDispatchedMail $m) use ($a, $packet) {
            return $m->hasTo($a->email) && str_contains($m->render(), $packet->gdrive_link);
        });
    }

    public function test_backfill_command_is_dry_by_default_and_applies_on_request(): void
    {
        [$doc, $records] = $this->atDispatch();
        $a = $this->userWithRole('Faculty');
        $this->dispatchTo($doc, $records, [$a->id]);
        $this->shared = [];

        $this->artisan('dts:grant-drive-access')->assertSuccessful();
        $this->assertSame([], $this->shared);

        $this->artisan('dts:grant-drive-access', ['--apply' => true])->assertSuccessful();
        $packet = $doc->attachments()->where('kind', 'packet')->firstOrFail();
        $this->assertContains([$packet->gdrive_file_id, $a->email], $this->shared);
    }
}

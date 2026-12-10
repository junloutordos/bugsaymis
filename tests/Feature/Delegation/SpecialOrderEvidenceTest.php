<?php

namespace Tests\Feature\Delegation;

use App\Models\DelegationRequest;
use App\Models\Issuance;
use App\Models\Role;
use App\Models\User;
use App\Services\Delegation\SpecialOrderEvidence;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class SpecialOrderEvidenceTest extends TestCase
{
    use RefreshDatabase;

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('s3');
    }

    private function emp(): User
    {
        return User::factory()->create(['account_type' => 'employee', 'status' => 'active']);
    }

    private function request(): DelegationRequest
    {
        return DelegationRequest::create([
            'request_no' => DelegationRequest::nextRequestNo(), 'delegator_id' => $this->emp()->id, 'delegate_id' => $this->emp()->id,
            'filed_by' => $this->emp()->id, 'starts_on' => now()->addDay()->toDateString(), 'ends_on' => now()->addDays(5)->toDateString(),
            'so_source' => 'upload', 'status' => 'pending_acceptance',
        ]);
    }

    private function pdf(int $extraBytes = 0): string
    {
        return 'data:application/pdf;base64,'.base64_encode("%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n".str_repeat('0', $extraBytes));
    }

    private function upload(array $over = []): array
    {
        return $over + ['source' => 'upload', 'number' => 'SO No. 2026-014', 'date' => '2026-12-01', 'file' => $this->pdf(), 'filename' => 'so-2026-014.pdf'];
    }

    private function issuance(array $over = []): Issuance
    {
        return Issuance::create($over + [
            'type' => 'SO', 'control_number' => 'SO-2026-12-'.uniqid(), 'reference_number' => 'SO No. 2026-031', 'series_no' => 1, 'year' => 2026, 'month' => 12,
            'title' => 'Designating an Officer-in-Charge', 'recipient_type' => 'all', 'status' => 'released',
            'released_at' => '2026-12-02 09:00:00', 'created_by' => $this->emp()->id,
        ]);
    }

    private function assertNothingStored(callable $fn, string $field): void
    {
        try {
            $fn();
            $this->fail('Expected a ValidationException');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($field, $e->errors());
        }
        $this->assertSame([], Storage::disk('s3')->allFiles());
    }

    public function test_upload_stores_private_file_and_records_metadata(): void
    {
        $r = $this->request();

        app(SpecialOrderEvidence::class)->attach($r, $this->upload());

        $r->refresh();
        $this->assertSame('upload', $r->so_source);
        $this->assertSame('SO No. 2026-014', $r->so_number);
        $this->assertSame('2026-12-01', $r->so_date->toDateString());
        $this->assertSame('application/pdf', $r->so_file_mime);
        $this->assertStringStartsWith('delegation-so/'.now()->year.'/'.$r->request_no.'-', $r->so_file_path);
        Storage::disk('s3')->assertExists($r->so_file_path);
    }

    public function test_png_scan_is_accepted(): void
    {
        $r = $this->request();

        app(SpecialOrderEvidence::class)->attach($r, $this->upload(['file' => 'data:image/png;base64,'.self::PNG, 'filename' => 'scan.png']));

        $this->assertSame('image/png', $r->fresh()->so_file_mime);
    }

    public function test_rejects_wrong_mime(): void
    {
        $this->assertNothingStored(fn () => app(SpecialOrderEvidence::class)->attach($this->request(), $this->upload([
            'file' => 'data:text/plain;base64,'.base64_encode('just text, not a scan'),
        ])), 'so_file');
    }

    public function test_rejects_over_ten_megabytes(): void
    {
        $this->assertNothingStored(fn () => app(SpecialOrderEvidence::class)->attach($this->request(), $this->upload([
            'file' => $this->pdf(10 * 1024 * 1024 + 1),
        ])), 'so_file');
    }

    public function test_rejects_bad_base64_and_empty_file(): void
    {
        $this->assertNothingStored(fn () => app(SpecialOrderEvidence::class)->attach($this->request(), $this->upload(['file' => 'data:application/pdf;base64,@@@not-base64@@@'])), 'so_file');
        $this->assertNothingStored(fn () => app(SpecialOrderEvidence::class)->attach($this->request(), $this->upload(['file' => 'data:application/pdf;base64,'])), 'so_file');
    }

    public function test_upload_requires_number_and_date(): void
    {
        $this->assertNothingStored(fn () => app(SpecialOrderEvidence::class)->attach($this->request(), $this->upload(['number' => ''])), 'so_number');
        $this->assertNothingStored(fn () => app(SpecialOrderEvidence::class)->attach($this->request(), $this->upload(['date' => ''])), 'so_date');
    }

    public function test_issuance_tag_copies_number_title_date(): void
    {
        $r = $this->request();
        $i = $this->issuance();

        app(SpecialOrderEvidence::class)->attach($r, ['source' => 'issuance', 'issuance_id' => $i->id]);

        $r->refresh();
        $this->assertSame('issuance', $r->so_source);
        $this->assertSame($i->id, $r->so_issuance_id);
        $this->assertSame('SO No. 2026-031', $r->so_number);
        $this->assertSame('Designating an Officer-in-Charge', $r->so_title);
        $this->assertSame('2026-12-02', $r->so_date->toDateString());
        $this->assertNull($r->so_file_path);
    }

    public function test_unreleased_or_wrong_type_issuance_rejected(): void
    {
        $draft = $this->issuance(['status' => 'draft', 'control_number' => 'SO-D-'.uniqid()]);
        $memo = $this->issuance(['type' => 'MEMO', 'control_number' => 'MEMO-'.uniqid()]);

        foreach ([$draft, $memo] as $i) {
            $this->assertNothingStored(fn () => app(SpecialOrderEvidence::class)->attach($this->request(), ['source' => 'issuance', 'issuance_id' => $i->id]), 'so_issuance_id');
        }
    }

    public function test_issuance_choices_search_by_number_or_title(): void
    {
        $this->issuance();
        $this->issuance(['control_number' => 'SO-X-'.uniqid(), 'reference_number' => 'SO No. 2026-090', 'title' => 'Travel of faculty']);
        $this->issuance(['type' => 'MEMO', 'control_number' => 'MEMO-'.uniqid(), 'title' => 'Officer memo']);

        $svc = app(SpecialOrderEvidence::class);

        $this->assertCount(2, $svc->issuanceChoices(''));
        $this->assertSame(['SO No. 2026-031'], array_column($svc->issuanceChoices('Officer'), 'number'));
    }

    public function test_party_can_download_stranger_gets_403_administrator_allowed(): void
    {
        $r = $this->request();
        app(SpecialOrderEvidence::class)->attach($r, $this->upload());
        $stranger = $this->emp();
        $admin = $this->emp();
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'Administrator']));

        $this->actingAs($r->delegate)->get(route('delegation.so.file', $r))->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->actingAs($r->delegator)->get(route('delegation.so.file', $r))->assertOk();
        $this->actingAs($r->filer)->get(route('delegation.so.file', $r))->assertOk();
        $this->actingAs($admin->fresh())->get(route('delegation.so.file', $r))->assertOk();
        $this->actingAs($stranger)->get(route('delegation.so.file', $r))->assertForbidden();
    }

    public function test_issuance_backed_request_has_no_file_to_download(): void
    {
        $r = $this->request();
        app(SpecialOrderEvidence::class)->attach($r, ['source' => 'issuance', 'issuance_id' => $this->issuance()->id]);

        $this->actingAs($r->delegator)->get(route('delegation.so.file', $r))->assertNotFound();
    }
}

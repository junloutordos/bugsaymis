<?php

namespace Tests\Feature\DocumentTracking;

use App\Models\Document;
use App\Services\DocumentNumberService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ExternalTrackingNumberTest extends TestCase
{
    use RefreshDatabase, BuildsApprovalChain;

    private function svc(): DocumentNumberService
    {
        return app(DocumentNumberService::class);
    }

    private function legacyDoc(string $no): void
    {
        $type = \App\Models\DocumentType::create(['name' => 'Letter', 'code' => 'LTR' . $no, 'lead_time_hours' => 24, 'routing_type' => 'sequential', 'applicable_to' => 'external']);
        Document::create([
            'tracking_no' => $no, 'document_type_id' => $type->id, 'subject' => 'x', 'priority' => 'Normal', 'urgency' => 'Normal',
            'origin_type' => 'external', 'created_by' => $this->user()->id, 'overall_status' => 'Completed', 'legacy_route_id' => $no,
        ]);
    }

    public function test_first_number_of_a_year_starts_at_one_with_the_filing_month(): void
    {
        $this->assertSame('2027-01-0001', $this->svc()->nextExternal(Carbon::create(2027, 1, 5)));
        $this->assertSame('2027-01-0002', $this->svc()->nextExternal(Carbon::create(2027, 1, 6)));
    }

    public function test_sequence_runs_across_months_and_resets_each_year(): void
    {
        $this->assertSame('2027-01-0001', $this->svc()->nextExternal(Carbon::create(2027, 1, 31)));
        $this->assertSame('2027-02-0002', $this->svc()->nextExternal(Carbon::create(2027, 2, 1)));
        $this->assertSame('2028-01-0001', $this->svc()->nextExternal(Carbon::create(2028, 1, 2)));
    }

    public function test_continues_after_the_highest_legacy_number_of_the_year(): void
    {
        $this->legacyDoc('2026-09-0820');
        $this->legacyDoc('2026-10-0836');
        $this->legacyDoc('2025-12-1024'); // other year is ignored

        $this->assertSame('2026-10-0837', $this->svc()->nextExternal(Carbon::create(2026, 10, 28)));
        $this->assertSame('2026-10-0838', $this->svc()->nextExternal(Carbon::create(2026, 10, 28)));
        $this->assertSame(0, DB::table('documents')->where('tracking_no', '2026-10-0837')->count());
    }

    public function test_internal_documents_keep_the_doc_format(): void
    {
        $type = \App\Models\DocumentType::create(['name' => 'Memo', 'code' => 'MEM', 'lead_time_hours' => 24, 'routing_type' => 'sequential', 'applicable_to' => 'internal']);
        $doc = Document::create([
            'tracking_no' => 'TEMP', 'document_type_id' => $type->id, 'subject' => 'x', 'priority' => 'Normal', 'urgency' => 'Normal',
            'origin_type' => 'internal', 'created_by' => $this->user()->id, 'overall_status' => 'In-Transit',
        ]);

        $this->assertMatchesRegularExpression('/^DOC-\d{4}-\d{5}$/', $doc->fresh()->tracking_no);
    }

    public function test_an_already_numbered_external_document_is_not_renamed(): void
    {
        $this->legacyDoc('2026-10-0836');

        $this->assertSame(1, Document::where('tracking_no', '2026-10-0836')->count());
        $this->assertSame(0, Document::where('tracking_no', 'like', 'DOC-%')->count());
    }
}

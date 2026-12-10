<?php

namespace Tests\Feature\Delegation;

use App\Models\DelegationRequest;
use App\Services\Delegation\DelegationRequestService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Delegation\Concerns\DelegationFixtures;
use Tests\TestCase;

class DelegationExportTest extends TestCase
{
    use DelegationFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeEvidence();
    }

    private function approved(): DelegationRequest
    {
        $r = $this->acceptedRequest(null, null, ['starts' => now()->toDateString()]);
        app(DelegationRequestService::class)->approve($this->admin(), $r, 'Verified');

        return $r->fresh();
    }

    public function test_a_party_downloads_the_pdf_record(): void
    {
        $r = $this->approved();

        $res = $this->actingAs($r->delegator)->get(route('delegation.requests.export', [$r, 'format' => 'pdf']));

        $res->assertOk();
        $this->assertStringStartsWith('%PDF', $res->getContent());
        $this->assertStringContainsString('application/pdf', $res->headers->get('Content-Type'));
    }

    public function test_a_party_downloads_the_xlsx_record_with_the_audit_trail(): void
    {
        $r = $this->approved();

        $res = $this->actingAs($r->delegate)->get(route('delegation.requests.export', [$r, 'format' => 'xlsx']));

        $res->assertOk();
        $body = $res->getContent();
        $this->assertStringStartsWith('PK', $body);
        $tmp = tempnam(sys_get_temp_dir(), 'doa').'.xlsx';
        file_put_contents($tmp, $body);
        $text = collect(\PhpOffice\PhpSpreadsheet\IOFactory::load($tmp)->getActiveSheet()->toArray())->flatten()->filter()->implode(' | ');
        unlink($tmp);
        $this->assertStringContainsString($r->request_no, $text);
        $this->assertStringContainsString('Approved by the Administrator', $text);
    }

    public function test_an_outsider_cannot_export(): void
    {
        $r = $this->approved();

        $this->actingAs($this->emp())->get(route('delegation.requests.export', [$r, 'format' => 'pdf']))->assertForbidden();
    }

    public function test_unknown_format_is_rejected(): void
    {
        $r = $this->approved();

        $this->actingAs($r->delegator)->get(route('delegation.requests.export', [$r, 'format' => 'doc']))->assertNotFound();
    }

    public function test_typed_text_that_looks_like_a_formula_is_written_as_text(): void
    {
        $r = $this->approved();
        $r->update(['reason' => '=HYPERLINK("http://evil.example","x")']);

        $body = $this->actingAs($r->delegator)->get(route('delegation.requests.export', [$r, 'xlsx']))->getContent();
        $tmp = tempnam(sys_get_temp_dir(), 'doa').'.xlsx';
        file_put_contents($tmp, $body);
        $sheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($tmp)->getActiveSheet();
        unlink($tmp);

        $hits = collect($sheet->getCellCollection()->getCoordinates())->filter(fn ($c) => $sheet->getCell($c)->getDataType() === 'f');
        $this->assertCount(0, $hits, 'no cell may hold a formula');
    }
}

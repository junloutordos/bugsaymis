<?php

namespace Tests\Feature\Signature;

use App\Models\Role;
use App\Models\SignatureEvent;
use App\Models\User;
use App\Services\Signature\SignatureActivityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class SignatureActivityExportTest extends TestCase
{
    use RefreshDatabase;

    private function event(User $u, array $o = []): SignatureEvent
    {
        return SignatureEvent::create($o + ['user_id' => $u->id, 'module' => 'Gate Pass', 'method' => 'pin', 'document_title' => 'GP-1', 'occurred_at' => now()]);
    }

    private function admin(): User
    {
        $a = User::factory()->create();
        $a->roles()->attach(Role::firstOrCreate(['name' => 'Administrator'])->id);

        return $a;
    }

    public function test_csv_opens_cleanly_in_excel_and_uses_the_pages_words(): void
    {
        $me = User::factory()->create(['name' => 'Maria Santos']);
        $this->event($me, ['method' => 'none', 'document_title' => '=HYPERLINK("x")']);

        $res = $this->actingAs($me)->get(route('signature.activity.export'));
        $csv = $res->streamedContent();

        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $this->assertStringContainsString('Document fingerprint (SHA-256)', $csv);
        $this->assertStringContainsString('No PIN check', $csv);
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringContainsString('maria-santos', $res->headers->get('Content-Disposition'));
    }

    public function test_the_pdf_report_is_a_real_pdf_for_your_own_activity(): void
    {
        $me = User::factory()->create();
        $this->event($me);

        $res = $this->actingAs($me)->get(route('signature.activity.pdf', ['module' => 'Gate Pass']));

        $res->assertOk();
        $this->assertSame('application/pdf', $res->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF', $res->getContent());
    }

    public function test_the_pdf_still_renders_when_nothing_matches(): void
    {
        $me = User::factory()->create();

        $this->actingAs($me)->get(route('signature.activity.pdf', ['q' => 'nothing like this']))->assertOk();
    }

    public function test_the_workbook_has_the_activity_and_an_about_sheet_with_the_filters(): void
    {
        $me = User::factory()->create(['name' => 'Maria Santos']);
        $this->event($me, ['document_title' => '=1+1']);
        $this->event($me, ['module' => 'Leave Application', 'document_title' => 'Other']);

        $res = $this->actingAs($me)->get(route('signature.activity.xlsx', ['module' => 'Gate Pass']));
        $res->assertOk();
        $book = IOFactory::load($res->baseResponse->getFile()->getPathname());

        $log = $book->getSheetByName('Signature activity');
        $this->assertSame('Document', $log->getCell('B1')->getValue());
        $this->assertSame('=1+1', $log->getCell('B2')->getValue());
        $this->assertSame(\PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING, $log->getCell('B2')->getDataType(), 'a title starting with = is text, never a formula');
        $this->assertSame('', (string) $log->getCell('B3')->getValue(), 'the Leave Application row is filtered out');

        $about = $book->getSheetByName('About this report');
        $this->assertSame('Maria Santos', $about->getCell('B2')->getValue());
        $this->assertStringContainsString('Gate Pass', $about->getCell('B4')->getValue());
    }

    public function test_nobody_can_export_someone_elses_activity_but_an_administrator_can_and_is_audited(): void
    {
        $other = User::factory()->create();
        $this->event($other);
        $me = User::factory()->create();

        foreach (['signature.activity.user.pdf', 'signature.activity.user.xlsx'] as $route) {
            $this->actingAs($me)->get(route($route, $other))->assertForbidden();
        }
        $this->actingAs($this->admin())->get(route('signature.activity.user.pdf', $other))->assertOk();
        $this->assertDatabaseHas('audit_logs', ['action' => 'signature.activity.viewed', 'auditable_id' => $other->id]);
    }

    public function test_filters_are_described_in_plain_words(): void
    {
        $lines = app(SignatureActivityService::class)->describeFilters(['q' => 'gate', 'method' => 'none', 'from' => '2026-12-01', 'to' => '2026-12-08']);

        $this->assertSame(['Document or module contains "gate"', 'Method: No PIN check', 'Dec 1, 2026 to Dec 8, 2026'], $lines);
        $this->assertSame([], app(SignatureActivityService::class)->describeFilters([]));
    }
}

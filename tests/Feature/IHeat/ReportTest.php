<?php

namespace Tests\Feature\IHeat;

use App\Models\Committee;
use App\Models\Division;
use App\Models\HR\HazardSetting;
use App\Models\IHeat\Assessment;
use App\Models\IHeat\Cycle;
use App\Models\User;
use App\Services\IHeat\IHeatWorkflowService;
use App\Services\IHeat\ReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ReportTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Support\AssumesSignerPin;

    private User $chair;
    private User $m1;
    private Cycle $cycle;
    private Division $division;

    protected function setUp(): void
    {
        parent::setUp();
        $this->division = Division::create(['division_name' => 'Curriculum and Instruction Division', 'status' => 'active']);
        $this->chair = $this->plantilla('Chair Person');
        $this->m1    = $this->plantilla('Member One');
        $committee = Committee::create(['name' => 'Hazard Allowance Committee', 'head_id' => $this->chair->id]);
        $committee->members()->attach($this->m1->id, ['role' => 'member']);
        HazardSetting::create(['committee_id' => $committee->id]);

        $this->cycle = $this->flow()->openCycle($this->chair, '2026 Assessment', '2026-12-01', '2026-12-31');
    }

    private function plantilla(string $name): User
    {
        return User::factory()->create(['name' => $name, 'status' => 'active', 'emp_category' => 'Plantilla Non-Teaching', 'badge_id' => (string) random_int(1000, 999999), 'division_id' => $this->division->id ?? null, 'position' => 'Chemist II']);
    }

    private function flow(): IHeatWorkflowService
    {
        return app(IHeatWorkflowService::class);
    }

    private function submitted(User $who): Assessment
    {
        $a = $this->flow()->startOrGet($who, $this->cycle);
        $this->flow()->saveDraft($a, $who, [
            'a' => 4, 'b' => ['biological' => 2, 'chemical' => 5, 'physical' => 2, 'radiological' => 1, 'mechanical_electrical' => 1, 'environmental' => 1, 'disaster_emergency' => 1],
            'c' => 5, 'd' => 1, 'e' => [],
        ], 'Chemistry Laboratory');

        return $this->flow()->submit($a->fresh(), $who, true, null);
    }

    private function approve(Assessment $a): Assessment
    {
        $this->flow()->beginReview($a->fresh(), $this->chair);
        foreach ([$this->chair, $this->m1] as $reviewer) {
            $this->flow()->decide($a->fresh(), $reviewer, $a->fresh()->revision, 'approved', null);
        }

        return $a->fresh();
    }

    public function test_totals_count_only_approved_assessments_and_pending_ones_are_listed(): void
    {
        $approved = $this->approve($this->submitted($this->plantilla('Ap Proved')));
        $this->submitted($this->plantilla('Pen Ding'));
        $this->flow()->startOrGet($this->plantilla('Dra Ft'), $this->cycle); // drafts are not in the report

        $report = app(ReportService::class)->roster($this->cycle);

        $this->assertSame(1, $report['totals']['approved']);
        $this->assertSame(1, $report['totals']['high']);
        $this->assertSame(0, $report['totals']['low']);
        $this->assertSame(1, $report['totals']['pending']);
        $this->assertCount(2, $report['divisions'][0]['rows']);
        $this->assertSame('Curriculum and Instruction Division', $report['divisions'][0]['name']);
        $this->assertSame($approved->final_index ?? $approved->declared_index, collect($report['divisions'][0]['rows'])->firstWhere('status', 'approved')['index']);
        $this->assertNull(collect($report['divisions'][0]['rows'])->firstWhere('status', 'submitted')['category']); // no category until approved
    }

    public function test_only_reviewers_and_managers_can_open_reports_and_the_roster(): void
    {
        $this->approve($this->submitted($this->plantilla('Ap Proved')));
        $employee = $this->plantilla('Plain Employee');

        $this->actingAs($employee)->get('/iheat/reports')->assertForbidden();
        $this->actingAs($employee)->get('/iheat/reports/roster?format=xlsx')->assertForbidden();

        $this->actingAs($this->m1)->get('/iheat/reports')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('IHeat/Reports')->where('totals.approved', 1)->has('divisions', 1));
    }

    public function test_roster_downloads_as_pdf_and_as_xlsx(): void
    {
        $this->approve($this->submitted($this->plantilla('Ap Proved')));

        $pdf = $this->actingAs($this->chair)->get('/iheat/reports/roster?format=pdf');
        $pdf->assertOk();
        $this->assertSame('application/pdf', $pdf->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF', $pdf->streamedContent());

        $xlsx = $this->actingAs($this->chair)->get('/iheat/reports/roster?format=xlsx');
        $xlsx->assertOk();
        $this->assertStringContainsString('spreadsheetml', (string) $xlsx->headers->get('Content-Type'));
    }

    public function test_the_person_pdf_is_for_the_owner_and_reviewers_from_submission_on(): void
    {
        $owner = $this->plantilla('Ow Ner');
        $draft = $this->flow()->startOrGet($owner, $this->cycle);

        // A draft has nothing to print.
        $this->actingAs($owner)->get("/iheat/reports/assessment/{$draft->id}")->assertNotFound();

        $a = $this->submitted($owner);

        // Submitted but not final: it prints as a provisional copy.
        $early = $this->actingAs($owner)->get("/iheat/reports/assessment/{$a->id}");
        $early->assertOk();
        $this->assertStringStartsWith('%PDF', $early->streamedContent());
        $this->actingAs($this->chair)->get("/iheat/reports/assessment/{$a->id}")->assertOk();

        $this->approve($a);

        $mine = $this->actingAs($owner)->get("/iheat/reports/assessment/{$a->id}");
        $mine->assertOk();
        $this->assertStringStartsWith('%PDF', $mine->streamedContent());
        $this->actingAs($this->m1)->get("/iheat/reports/assessment/{$a->id}")->assertOk();

        $stranger = $this->plantilla('Stran Ger');
        $this->actingAs($stranger)->get("/iheat/reports/assessment/{$a->id}")->assertForbidden();
    }

    public function test_the_person_pdf_data_uses_the_signatories_frozen_at_approval(): void
    {
        $a = $this->approve($this->submitted($this->plantilla('Ow Ner')));

        $data = app(ReportService::class)->assessment($a);

        $this->assertSame('High Risk', $data['category']);
        $this->assertEqualsCanonicalizing(['Chair Person', 'Member One'], collect($data['signatories'])->pluck('name')->all());
        $this->assertSame('3.15', $data['declared_index']);
        $this->assertCount(5, $data['components']);
    }

    public function test_free_text_in_the_excel_roster_is_never_treated_as_a_formula(): void
    {
        $who = $this->plantilla('Ev Il');
        $a = $this->flow()->startOrGet($who, $this->cycle);
        $this->flow()->saveDraft($a, $who, [
            'a' => 4, 'b' => ['biological' => 2, 'chemical' => 5, 'physical' => 2, 'radiological' => 1, 'mechanical_electrical' => 1, 'environmental' => 1, 'disaster_emergency' => 1],
            'c' => 5, 'd' => 1, 'e' => [],
        ], '=HYPERLINK("http://example.test","Click")');
        $this->flow()->submit($a->fresh(), $who, true, null);

        $stored = sys_get_temp_dir().'/iheat-'.uniqid().'.xlsx';
        file_put_contents($stored, \Maatwebsite\Excel\Facades\Excel::raw(new \App\Exports\IHeatRosterExport(app(ReportService::class)->roster($this->cycle)), \Maatwebsite\Excel\Excel::XLSX));
        $sheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($stored)->getActiveSheet();
        @unlink($stored);

        $cell = $sheet->getCell('D2'); // workstation
        $this->assertSame(\PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING, $cell->getDataType());
        $this->assertSame('=HYPERLINK("http://example.test","Click")', $cell->getValue());
    }
}

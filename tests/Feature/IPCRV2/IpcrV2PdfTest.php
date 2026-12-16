<?php

namespace Tests\Feature\IPCRV2;

use App\Models\EmployeeFunction;
use App\Models\IPCRRatingPeriod;
use App\Models\IPCRV2\IpcrV2Record;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\IPCRV2\IpcrV2PdfService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class IpcrV2PdfTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_stream_their_own_ipcr_v2_pdf(): void
    {
        $role = Role::create(['name' => 'Faculty']);
        $ids = collect(['ipcr.v2.view'])->map(fn ($name) => Permission::firstOrCreate(['name' => $name], ['module' => 'IPCR V2', 'description' => 'x'])->id);
        $role->permissions()->attach($ids);
        $employee = User::factory()->create();
        $employee->roles()->attach($role->id);

        $period = IPCRRatingPeriod::create(['label' => 'x', 'year' => 2026, 'semester' => 1, 'status' => 'open']);
        $record = IpcrV2Record::create(['user_id' => $employee->id, 'rating_period_id' => $period->id]);

        $response = $this->actingAs($employee)->get(route('ipcr-v2-pdf.show', $record->id));

        $response->assertOk();
        $response->assertHeader('content-type', 'application/pdf');
    }

    public function test_unrelated_faculty_cannot_stream_another_employees_pdf(): void
    {
        $role = Role::create(['name' => 'Faculty']);
        $ids = collect(['ipcr.v2.view'])->map(fn ($name) => Permission::firstOrCreate(['name' => $name], ['module' => 'IPCR V2', 'description' => 'x'])->id);
        $role->permissions()->attach($ids);
        $viewer = User::factory()->create();
        $viewer->roles()->attach($role->id);

        $other = User::factory()->create();
        $period = IPCRRatingPeriod::create(['label' => 'x', 'year' => 2026, 'semester' => 1, 'status' => 'open']);
        $record = IpcrV2Record::create(['user_id' => $other->id, 'rating_period_id' => $period->id]);

        $this->actingAs($viewer)->get(route('ipcr-v2-pdf.show', $record->id))->assertForbidden();
    }

    public function test_html_shows_real_success_indicator_and_merges_multi_plan_function_rows(): void
    {
        $employee = User::factory()->create();
        $period = IPCRRatingPeriod::create(['label' => 'x', 'year' => 2026, 'semester' => 1, 'status' => 'open']);
        $record = IpcrV2Record::create(['user_id' => $employee->id, 'rating_period_id' => $period->id]);
        $coreFunction = EmployeeFunction::create(['user_id' => $employee->id, 'function_type' => 'core', 'source_type' => 'wdp', 'label' => 'IT Management', 'weight_percent' => 100]);

        $record->coreItems()->create([
            'employee_function_id' => $coreFunction->id, 'label' => 'IT Management', 'weight_percent' => 50,
            'success_indicator' => 'Deliver IT support within SLA', 'mov_link' => 'https://drive.example/report.pdf',
        ]);
        $record->coreItems()->create([
            'employee_function_id' => $coreFunction->id, 'label' => 'IT Management', 'weight_percent' => 50,
            'success_indicator' => 'Job requests completed on time',
        ]);
        $record->supportItems()->create([
            'label' => 'Administrative', 'success_indicator' => 'DTR submitted on time', 'target' => '100% compliance',
        ]);

        $html = (new IpcrV2PdfService())->renderHtml($record->fresh(['coreItems', 'supportItems', 'user', 'period']));

        $this->assertStringContainsString('Deliver IT support within SLA', $html);
        $this->assertStringContainsString('Job requests completed on time', $html);
        $this->assertStringContainsString('MOV: https://drive.example/report.pdf', $html);
        $this->assertStringContainsString('DTR submitted on time', $html);
        $this->assertStringContainsString('100% compliance', $html);
        $this->assertStringNotContainsString('100% delivered', $html);
        $this->assertStringContainsString('rowspan="2">IT Management', $html);
        $this->assertStringContainsString('Discussed with', $html);
        $this->assertStringContainsString('Assessed by', $html);
        $this->assertStringContainsString('Final Rating by', $html);
    }

    public function test_html_prints_the_comments_and_recommendations_section_with_line_breaks(): void
    {
        $employee = User::factory()->create();
        $period = IPCRRatingPeriod::create(['label' => 'x', 'year' => 2026, 'semester' => 1, 'status' => 'open']);
        $record = IpcrV2Record::create([
            'user_id' => $employee->id, 'rating_period_id' => $period->id,
            'comments_recommendations' => "Attend the <b>data privacy</b> seminar.\nMentor a new hire.",
        ]);

        $html = (new IpcrV2PdfService())->renderHtml($record->fresh(['coreItems', 'supportItems', 'user', 'period']));

        $this->assertStringContainsString('Comments and Recommendations for Development Purposes', $html);
        $this->assertStringContainsString("Attend the &lt;b&gt;data privacy&lt;/b&gt; seminar.<br />\nMentor a new hire.", $html);
    }

    public function test_html_still_prints_the_comments_heading_when_no_comment_was_written(): void
    {
        $employee = User::factory()->create();
        $period = IPCRRatingPeriod::create(['label' => 'x', 'year' => 2026, 'semester' => 1, 'status' => 'open']);
        $record = IpcrV2Record::create(['user_id' => $employee->id, 'rating_period_id' => $period->id]);

        $html = (new IpcrV2PdfService())->renderHtml($record->fresh(['coreItems', 'supportItems', 'user', 'period']));

        $this->assertStringContainsString('Comments and Recommendations for Development Purposes', $html);
        $this->assertStringContainsString('&mdash;', $html);
    }

    public function test_signature_block_shows_employee_supervisor_and_ocd_names_with_legend_last(): void
    {
        $employee = User::factory()->create(['name' => 'Junlou Tordos', 'position' => 'MIS Head']);
        $period = IPCRRatingPeriod::create(['label' => 'x', 'year' => 2026, 'semester' => 1, 'status' => 'open']);
        $record = IpcrV2Record::create(['user_id' => $employee->id, 'rating_period_id' => $period->id]);

        $html = (new IpcrV2PdfService())->renderHtml($record->fresh(['coreItems', 'supportItems', 'user', 'period']));

        $this->assertStringContainsString(strtoupper('Junlou Tordos'), $html);
        $this->assertStringContainsString('MIS Head', $html);

        $signaturePos = strpos($html, 'Discussed with');
        $legendPos = strpos($html, 'Legend:');
        $this->assertNotFalse($signaturePos);
        $this->assertNotFalse($legendPos);
        $this->assertGreaterThan($signaturePos, $legendPos, 'Legend must come after the signature block, as the last thing in the document.');
    }

    public function test_html_merges_a_functions_rows_even_when_they_are_not_adjacent(): void
    {
        $employee = User::factory()->create();
        $period = IPCRRatingPeriod::create(['label' => 'x', 'year' => 2026, 'semester' => 1, 'status' => 'open']);
        $record = IpcrV2Record::create(['user_id' => $employee->id, 'rating_period_id' => $period->id]);
        $english = EmployeeFunction::create(['user_id' => $employee->id, 'function_type' => 'core', 'source_type' => 'wdp', 'label' => 'English 4', 'weight_percent' => 50]);
        $adviser = EmployeeFunction::create(['user_id' => $employee->id, 'function_type' => 'core', 'source_type' => 'wdp', 'label' => 'Scholar Adviser', 'weight_percent' => 50]);

        // The way a later-tagged plan lands: English 4's extra rows are created after the adviser's row.
        $record->coreItems()->create(['employee_function_id' => $english->id, 'label' => 'English 4', 'weight_percent' => 12.5, 'success_indicator' => 'Students rating']);
        $record->coreItems()->create(['employee_function_id' => $adviser->id, 'label' => 'Scholar Adviser', 'weight_percent' => 50, 'success_indicator' => 'Adviser report']);
        $record->coreItems()->create(['employee_function_id' => $english->id, 'label' => 'English 4', 'weight_percent' => 12.5, 'success_indicator' => 'Supervisor rating']);
        $record->coreItems()->create(['employee_function_id' => $english->id, 'label' => 'English 4', 'weight_percent' => 12.5, 'success_indicator' => 'Materials rating']);

        $html = (new IpcrV2PdfService())->renderHtml($record->fresh(['coreItems', 'supportItems', 'user', 'period']));

        $this->assertStringContainsString('rowspan="3">English 4', $html);
        $this->assertLessThan(strpos($html, 'Adviser report'), strpos($html, 'Materials rating'));
    }
}

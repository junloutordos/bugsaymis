<?php

namespace Tests\Feature\Payroll;

use App\Models\Payroll\PayrollComponent;
use App\Models\Payroll\PayrollPeriod;
use App\Models\Payroll\PayrollPeriodLine;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PayrollSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_workbench_tables_and_key_columns_exist(): void
    {
        foreach (['payroll_salary_bases', 'payroll_components', 'payroll_periods', 'payroll_period_lines', 'payroll_line_amounts'] as $t) {
            $this->assertTrue(Schema::hasTable($t), $t);
        }
        $this->assertTrue(Schema::hasColumns('payroll_period_lines', ['is_manual_add', 'first_half', 'second_half', 'flags_json']));
        $this->assertTrue(Schema::hasColumns('payroll_line_amounts', ['origin', 'auto_value']));
    }

    public function test_component_catalogue_is_seeded_in_sheet_order(): void
    {
        $codes = PayrollComponent::orderBy('sort_order')->pluck('code')->all();
        foreach (['BASIC', 'PERA', 'TARDINESS_LAWOP', 'BIR', 'GSIS_RLIP', 'PHIC', 'COOP', 'LANDBANK'] as $c) {
            $this->assertContains($c, $codes);
        }
        $this->assertSame('BASIC', $codes[0]);
        $this->assertSame('gsis_contribution', PayrollComponent::where('code', 'GSIS_RLIP')->value('maps_to_item_column'));
    }

    public function test_one_period_per_month_and_one_line_per_employee(): void
    {
        $p = PayrollPeriod::create(['year' => 2026, 'month' => 11, 'payroll_no' => '2026-11-001', 'fund_cluster' => '01101101', 'status' => 'draft', 'attendance_year' => 2026, 'attendance_month' => 10]);

        try {
            PayrollPeriod::create(['year' => 2026, 'month' => 11, 'payroll_no' => '2026-11-002', 'fund_cluster' => '01101101', 'status' => 'draft', 'attendance_year' => 2026, 'attendance_month' => 10]);
            $this->fail('duplicate month accepted');
        } catch (QueryException) {
            $this->assertTrue(true);
        }

        $u = User::factory()->create();
        PayrollPeriodLine::create(['period_id' => $p->id, 'user_id' => $u->id, 'serial' => 1, 'section' => 'STAFF', 'name' => 'X']);
        $this->expectException(QueryException::class);
        PayrollPeriodLine::create(['period_id' => $p->id, 'user_id' => $u->id, 'serial' => 2, 'section' => 'STAFF', 'name' => 'X']);
    }

    public function test_period_is_editable_only_while_draft_or_computed(): void
    {
        $this->assertTrue((new PayrollPeriod(['status' => 'draft']))->isEditable());
        $this->assertTrue((new PayrollPeriod(['status' => 'computed']))->isEditable());
        $this->assertFalse((new PayrollPeriod(['status' => 'closed']))->isEditable());
    }

    public function test_imported_period_source_and_variance_run_table_exist(): void
    {
        $this->assertTrue(Schema::hasColumn('payroll_periods', 'source'));
        $this->assertTrue(Schema::hasColumns('payroll_variance_runs', ['period_id', 'filename', 's3_key', 'sheet_name', 'summary', 'details', 'created_by']));

        $p = PayrollPeriod::create(['year' => 2026, 'month' => 11, 'payroll_no' => 'X-1', 'fund_cluster' => '01101101', 'status' => 'draft', 'attendance_year' => 2026, 'attendance_month' => 10]);
        $this->assertSame('mis', $p->fresh()->source);
        $this->assertFalse($p->fresh()->isImported());
        $p->update(['source' => 'import']);
        $this->assertTrue($p->fresh()->isImported());

        $run = $p->varianceRuns()->create(['filename' => 'x.xlsx', 'sheet_name' => 'NOVEMBER', 'summary' => ['real' => 1], 'details' => [['kind' => 'real']]]);
        $this->assertSame(['real' => 1], $run->fresh()->summary);
    }
}

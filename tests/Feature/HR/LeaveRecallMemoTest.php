<?php

namespace Tests\Feature\HR;

use App\Models\Division;
use App\Models\HR\LeaveApplication;
use App\Models\HR\LeaveRecall;
use App\Models\HR\LeaveType;
use App\Models\Role;
use App\Models\User;
use App\Services\HR\LeaveRecallMemoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class LeaveRecallMemoTest extends TestCase
{
    use RefreshDatabase;

    private LeaveRecall $recall;
    private User $employee;
    private User $ocd;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('s3');

        $vl = LeaveType::create(['code' => 'VL', 'name' => 'Vacation Leave', 'is_creditable' => false, 'is_deductible' => false, 'requires_approval' => true, 'with_pay' => true, 'is_active' => true, 'recallable' => true]);
        $chief = User::factory()->create();
        $division = Division::create(['division_name' => 'Finance Division', 'acronym' => 'FAD', 'division_chief_id' => $chief->id, 'status' => 'active']);
        $this->employee = User::factory()->create(['division_id' => $division->id, 'name' => 'Juan Cruz']);
        $this->ocd = User::factory()->create(['name' => 'Maria Santos']);
        $this->ocd->roles()->attach(Role::firstOrCreate(['name' => 'OCD'])->id);

        $leave = LeaveApplication::create(['user_id' => $this->employee->id, 'leave_type_id' => $vl->id, 'date_from' => '2026-12-22', 'date_to' => '2026-12-23', 'dates' => ['2026-12-22', '2026-12-23'], 'days_applied' => 2, 'status' => 'approved']);
        $this->recall = LeaveRecall::create([
            'recall_no' => 'RC-2026-0007', 'leave_application_id' => $leave->id, 'dates' => ['2026-12-22', '2026-12-23'], 'days' => 2,
            'exigency' => 'Year-end COA audit requires the employee to certify disbursement vouchers.', 'status' => 'approved',
            'recommended_by' => $chief->id, 'recommended_at' => now(), 'decided_by' => $this->ocd->id, 'decided_at' => now(), 'credits_restored' => 2,
        ]);
    }

    public function test_memo_html_has_the_order_the_dates_the_exigency_and_the_credit_statement(): void
    {
        $html = app(LeaveRecallMemoService::class)->html($this->recall);

        $this->assertStringContainsString('RC-2026-0007', $html);
        $this->assertStringContainsString('MEMORANDUM', $html);
        $this->assertStringContainsString('JUAN CRUZ', $html);
        $this->assertStringContainsString('December 22, 2026', $html);
        $this->assertStringContainsString('December 23, 2026', $html);
        $this->assertStringContainsString('Year-end COA audit requires', $html);
        $this->assertStringContainsString('restored to your leave credits', $html);
        $this->assertStringContainsString('MARIA SANTOS', $html);
        $this->assertStringContainsString('Campus Director', $html);
        $this->assertStringContainsString('Acknowledged by', $html);
    }

    public function test_memo_has_no_indigo_or_purple_colour_values(): void
    {
        $html = strtolower(app(LeaveRecallMemoService::class)->html($this->recall));

        foreach (['#4f46e5', '#6366f1', '#4338ca', '#7c3aed', '#8b5cf6', 'indigo', 'purple', 'gradient'] as $bad) {
            $this->assertStringNotContainsString($bad, $html);
        }
    }

    public function test_generate_stores_a_pdf_and_sets_memo_path(): void
    {
        $path = app(LeaveRecallMemoService::class)->generate($this->recall);

        $this->assertSame('leave-recalls/RC-2026-0007.pdf', $path);
        Storage::disk('s3')->assertExists($path);
        $this->assertStringStartsWith('%PDF', Storage::disk('s3')->get($path));
        $this->assertSame($path, $this->recall->fresh()->memo_path);
    }

    public function test_stream_returns_the_stored_pdf_or_builds_it_when_missing(): void
    {
        $service = app(LeaveRecallMemoService::class);

        $this->assertStringStartsWith('%PDF', $service->stream($this->recall));   // none stored yet: built on demand
        $this->assertNotNull($this->recall->fresh()->memo_path);
    }
}

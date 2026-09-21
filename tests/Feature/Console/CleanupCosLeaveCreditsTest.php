<?php

namespace Tests\Feature\Console;

use App\Models\HR\LeaveApplication;
use App\Models\HR\LeaveCredit;
use App\Models\HR\LeaveCreditTransaction;
use App\Models\HR\LeaveType;
use App\Models\HR\ServiceCreditRecord;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CleanupCosLeaveCreditsTest extends TestCase
{
    use RefreshDatabase;

    private LeaveType $vl;
    private User $pnt;
    private User $plantillaTeacher;
    private User $cosNt;
    private User $cosTeacher;

    protected function setUp(): void
    {
        parent::setUp();

        $this->vl = LeaveType::create([
            'code' => 'VL', 'name' => 'Vacation Leave', 'is_creditable' => true, 'is_deductible' => true,
            'requires_approval' => true, 'with_pay' => true, 'is_active' => true, 'sort_order' => 1,
        ]);

        $this->pnt              = $this->employee('Plantilla Non-Teaching');
        $this->plantillaTeacher = $this->employee('Plantilla Teaching');
        $this->cosNt            = $this->employee('COS Non Teaching');
        $this->cosTeacher       = $this->employee('COS Teaching');

        foreach ([$this->pnt, $this->cosNt, $this->cosTeacher] as $user) {
            LeaveCredit::create(['user_id' => $user->id, 'leave_type_id' => $this->vl->id, 'year' => 2026, 'earned' => 8, 'used' => 1]);
            LeaveCreditTransaction::create([
                'user_id' => $user->id, 'leave_type_id' => $this->vl->id, 'year' => 2026,
                'type' => 'ACCRUAL', 'amount' => 1.25, 'balance_after' => 7, 'remarks' => 'Monthly accrual — 2026-9',
            ]);
        }

        foreach ([$this->plantillaTeacher, $this->cosTeacher] as $user) {
            ServiceCreditRecord::create([
                'user_id' => $user->id, 'service_date' => '2026-09-01', 'service_type' => 'other',
                'hours_rendered' => 8, 'days_equivalent' => 1, 'status' => 'approved', 'expires_at' => '2027-09-01',
            ]);
        }
    }

    private function employee(string $category): User
    {
        return User::factory()->create(['emp_category' => $category, 'account_type' => 'employee', 'status' => 'active']);
    }

    public function test_dry_run_reports_counts_and_changes_nothing(): void
    {
        Storage::fake('s3');

        $exit = Artisan::call('leave:cleanup-cos-credits');

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('DRY RUN', Artisan::output());
        $this->assertSame(3, LeaveCredit::count());
        $this->assertSame(3, LeaveCreditTransaction::count());
        $this->assertSame(2, ServiceCreditRecord::count());
        $this->assertSame([], Storage::disk('s3')->allFiles());
    }

    public function test_apply_backs_up_then_deletes_only_cos_rows(): void
    {
        Storage::fake('s3');
        LeaveApplication::create([
            'user_id' => $this->cosNt->id, 'leave_type_id' => $this->vl->id, 'date_from' => '2026-09-08',
            'date_to' => '2026-09-08', 'dates' => ['2026-09-08'], 'days_applied' => 1, 'status' => 'approved',
            'days_deducted' => 1,
        ]);

        $exit = Artisan::call('leave:cleanup-cos-credits', ['--apply' => true]);

        $this->assertSame(0, $exit);

        // COS rows are gone; Plantilla rows survive.
        $this->assertSame([$this->pnt->id], LeaveCredit::pluck('user_id')->all());
        $this->assertSame([$this->pnt->id], LeaveCreditTransaction::pluck('user_id')->all());
        $this->assertSame([$this->plantillaTeacher->id], ServiceCreditRecord::pluck('user_id')->all());

        // Leave applications are never touched.
        $this->assertSame(1, LeaveApplication::count());
        $this->assertEquals(1, (float) LeaveApplication::first()->days_deducted);

        // One CSV backup per non-empty table, under the run-timestamped prefix.
        $files = Storage::disk('s3')->allFiles('backups/leave-cleanup');
        $this->assertCount(3, $files);
        $creditsCsv = collect($files)->first(fn ($f) => str_ends_with($f, 'leave_credits.csv'));
        $this->assertNotNull($creditsCsv);
        $this->assertStringContainsString('user_id', Storage::disk('s3')->get($creditsCsv));
        $this->assertStringContainsString((string) $this->cosNt->id, Storage::disk('s3')->get($creditsCsv));
    }
}

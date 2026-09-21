<?php

namespace Tests\Feature\HR;

use App\Models\Division;
use App\Models\HR\LeaveApplication;
use App\Models\HR\LeaveCredit;
use App\Models\HR\LeaveCreditTransaction;
use App\Models\HR\LeaveType;
use App\Models\HR\ServiceCreditRecord;
use App\Models\User;
use App\Services\HR\LeaveCreditService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LeaveEntitlementTest extends TestCase
{
    use RefreshDatabase;

    private LeaveType $vl;
    private LeaveType $sl;
    private LeaveType $cto;

    protected function setUp(): void
    {
        parent::setUp();

        $this->vl  = $this->leaveType('VL', 'Vacation Leave', 1);
        $this->sl  = $this->leaveType('SL', 'Sick Leave', 2);
        $this->cto = $this->leaveType('CTO', 'Compensatory Time Off', 3);
    }

    private function leaveType(string $code, string $name, int $sort): LeaveType
    {
        return LeaveType::create([
            'code'              => $code,
            'name'              => $name,
            'is_creditable'     => true,
            'is_deductible'     => true,
            'requires_approval' => true,
            'with_pay'          => true,
            'is_active'         => true,
            'sort_order'        => $sort,
        ]);
    }

    private function service(): LeaveCreditService
    {
        return app(LeaveCreditService::class);
    }

    private function employee(?string $category, array $attrs = []): User
    {
        return User::factory()->create(array_merge([
            'emp_category' => $category,
            'account_type' => 'employee',
            'status'       => 'active',
        ], $attrs));
    }

    private function chiefOf(string $acronym, User $chief): Division
    {
        return Division::create([
            'division_name'     => $acronym.' Division',
            'acronym'           => $acronym,
            'division_chief_id' => $chief->id,
            'status'            => 'active',
        ]);
    }

    public function test_is_cos_matches_only_the_two_cos_categories(): void
    {
        $svc = $this->service();

        $this->assertTrue($svc->isCos($this->employee('COS Non Teaching')));
        $this->assertTrue($svc->isCos($this->employee('COS Teaching')));
        $this->assertFalse($svc->isCos($this->employee('Plantilla Non-Teaching')));
        $this->assertFalse($svc->isCos($this->employee('Plantilla Teaching')));
        $this->assertFalse($svc->isCos($this->employee(null)));
    }

    public function test_entitlement_matrix_for_regular_employees(): void
    {
        $svc = $this->service();

        $this->assertTrue($svc->isEntitledToLeaveCredits($this->employee('Plantilla Non-Teaching')));
        $this->assertFalse($svc->isEntitledToLeaveCredits($this->employee('Plantilla Teaching')));
        $this->assertFalse($svc->isEntitledToLeaveCredits($this->employee('COS Non Teaching')));
        $this->assertFalse($svc->isEntitledToLeaveCredits($this->employee('COS Teaching')));
        $this->assertFalse($svc->isEntitledToLeaveCredits($this->employee(null)));
    }

    public function test_ssd_and_cid_plantilla_teaching_chiefs_are_entitled(): void
    {
        $svc = $this->service();
        $ssd = $this->employee('Plantilla Teaching');
        $cid = $this->employee('Plantilla Teaching');
        $this->chiefOf('SSD', $ssd);
        $this->chiefOf('CID', $cid);

        $this->assertTrue($svc->isSpecialDivisionChief($ssd));
        $this->assertTrue($svc->isEntitledToLeaveCredits($ssd));
        $this->assertTrue($svc->isEntitledToLeaveCredits($cid));
        $this->assertEqualsCanonicalizing([$ssd->id, $cid->id], $svc->specialDivisionChiefIds());
    }

    public function test_cos_teaching_chief_is_not_a_special_chief(): void
    {
        $svc      = $this->service();
        $cosChief = $this->employee('COS Teaching');
        $this->chiefOf('SSD', $cosChief);

        $this->assertFalse($svc->isSpecialDivisionChief($cosChief));
        $this->assertFalse($svc->isEntitledToLeaveCredits($cosChief));
        $this->assertNotContains($cosChief->id, $svc->specialDivisionChiefIds());
    }

    public function test_service_credit_eligibility_and_credit_admin_scope(): void
    {
        $svc = $this->service();

        $this->assertTrue($svc->isServiceCreditEligible($this->employee('Plantilla Teaching')));
        $this->assertFalse($svc->isServiceCreditEligible($this->employee('COS Teaching')));
        $this->assertFalse($svc->isServiceCreditEligible($this->employee('Plantilla Non-Teaching')));

        $this->assertTrue($svc->isCreditAdministrable($this->employee('Plantilla Teaching')));
        $this->assertTrue($svc->isCreditAdministrable($this->employee('Plantilla Non-Teaching')));
        $this->assertFalse($svc->isCreditAdministrable($this->employee('COS Non Teaching')));
        $this->assertFalse($svc->isCreditAdministrable($this->employee(null)));
    }

    public function test_monthly_accrual_covers_only_entitled_employees(): void
    {
        $plantillaNt       = $this->employee('Plantilla Non-Teaching');
        $cosNt             = $this->employee('COS Non Teaching');
        $cosTeaching       = $this->employee('COS Teaching');
        $plantillaTeaching = $this->employee('Plantilla Teaching');
        $noCategory        = $this->employee(null);
        $ssdChief          = $this->employee('Plantilla Teaching');
        $this->chiefOf('SSD', $ssdChief);
        $cosChief          = $this->employee('COS Teaching');
        $this->chiefOf('CID', $cosChief);

        $count = $this->service()->accrueMonthlyCredits(2026, 10);

        $this->assertSame(2, $count);

        foreach ([$plantillaNt, $ssdChief] as $user) {
            foreach ([$this->vl, $this->sl] as $type) {
                $this->assertEqualsWithDelta(1.25, (float) LeaveCredit::where('user_id', $user->id)
                    ->where('leave_type_id', $type->id)->where('year', 2026)->value('earned'), 0.0001);
            }
        }

        foreach ([$cosNt, $cosTeaching, $plantillaTeaching, $noCategory, $cosChief] as $user) {
            $this->assertSame(0, LeaveCredit::where('user_id', $user->id)->count(), "{$user->emp_category} must not accrue");
            $this->assertSame(0, LeaveCreditTransaction::where('user_id', $user->id)->count());
        }
    }

    public function test_monthly_accrual_is_still_idempotent(): void
    {
        $user = $this->employee('Plantilla Non-Teaching');

        $this->service()->accrueMonthlyCredits(2026, 10);
        $this->service()->accrueMonthlyCredits(2026, 10);

        $this->assertEqualsWithDelta(1.25, (float) LeaveCredit::where('user_id', $user->id)
            ->where('leave_type_id', $this->vl->id)->value('earned'), 0.0001);
        $this->assertSame(2, LeaveCreditTransaction::where('user_id', $user->id)->where('type', 'ACCRUAL')->count());
    }
}

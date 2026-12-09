<?php

namespace Tests\Feature\Payroll;

use App\Models\Payroll\PayrollPeriod;
use App\Models\Payroll\PayrollSalaryBasis;
use App\Models\Payroll\PayrollSignatorySlot;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\DigitalSignatureService;
use App\Services\Payroll\Workbench\PayrollCertificationService;
use App\Services\Payroll\Workbench\PayrollComputeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class PayrollCertificationHttpTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Support\AssumesSignatureImage;

    private const POSITIONS = ['A1' => 'AO-V/HRMO Designate', 'A2' => 'SAO', 'B' => 'Accountant II', 'C' => 'Director III', 'D' => 'Admin. Officer III/Cashier II'];

    /** @var array<string,User> */
    private array $holders = [];

    private function grant(User $u, array $perms): User
    {
        $role = Role::create(['name' => 'PC '.uniqid()]);
        foreach ($perms as $p) {
            $role->permissions()->attach(Permission::firstOrCreate(['name' => $p], ['module' => 'Payroll', 'description' => $p])->id);
        }
        $u->roles()->attach($role->id);

        return $u;
    }

    private function editor(): User
    {
        return $this->grant(User::factory()->create(['account_type' => 'admin']), ['payroll.workbench.view', 'payroll.workbench.edit', 'payroll.reports.view']);
    }

    private function setup2(): PayrollPeriod
    {
        foreach (self::POSITIONS as $code => $position) {
            $u = User::factory()->create(['name' => "Holder {$code}", 'position' => $position, 'status' => 'active', 'emp_category' => 'COS Non Teaching', 'account_type' => 'employee']);
            app(DigitalSignatureService::class)->setPin($u, '123456');
            $this->grant($u, ['payroll.certify', 'payroll.workbench.view']);
            $this->holders[$code] = $u;
        }
        $e = User::factory()->create(['name' => 'Baguio, Louege N.', 'emp_category' => 'Plantilla Non-Teaching', 'account_type' => 'employee', 'status' => 'active', 'position' => 'SRA']);
        PayrollSalaryBasis::create(['user_id' => $e->id, 'monthly_rate' => 24329, 'effective_from' => '2026-01-01', 'source' => 'manual']);
        $p = PayrollPeriod::create(['year' => 2026, 'month' => 11, 'payroll_no' => '2026-11-001', 'fund_cluster' => '01101101', 'status' => 'draft', 'attendance_year' => 2026, 'attendance_month' => 10]);
        app(PayrollComputeService::class)->compute($p);

        return $p->fresh();
    }

    public function test_guests_and_unauthorised_users_are_kept_out(): void
    {
        $p = $this->setup2();
        $this->post(route('payroll.workbench.submit', $p))->assertRedirect();
        $this->actingAs(User::factory()->create(['account_type' => 'admin']))->post(route('payroll.workbench.submit', $p))->assertForbidden();
        $this->actingAs(User::factory()->create(['account_type' => 'admin']))->get(route('payroll.workbench.form.pdf', $p))->assertForbidden();
    }

    public function test_a_signatory_with_only_the_certify_permission_can_open_the_payroll_and_the_form(): void
    {
        $p = $this->setup2();
        $only = $this->grant(User::factory()->create(['account_type' => 'admin']), ['payroll.certify']);

        $this->actingAs($only)->get(route('payroll.workbench.index'))->assertOk();
        $this->actingAs($only)->get(route('payroll.workbench.show', $p))->assertOk();
        $this->actingAs($only)->get(route('payroll.workbench.form.pdf', [$p, 'mode' => 'blank']))->assertOk();
        $this->actingAs($only)->post(route('payroll.workbench.submit', $p))->assertForbidden();
    }

    public function test_submit_then_sign_in_order_moves_the_status_and_the_show_props_follow(): void
    {
        $p = $this->setup2();
        $editor = $this->editor();

        $this->actingAs($editor)->post(route('payroll.workbench.submit', $p))->assertRedirect()->assertSessionHas('success');
        $this->assertSame('in_certification', $p->fresh()->status);

        $this->actingAs($this->holders['B'])->postJson(route('payroll.workbench.sign', $p), ['slot' => 'B', 'pin' => '123456'])->assertStatus(422);
        foreach (['A1', 'A2', 'B', 'C'] as $slot) {
            $this->actingAs($this->holders[$slot])->postJson(route('payroll.workbench.sign', $p), ['slot' => $slot, 'pin' => '123456'])->assertOk();
        }
        $this->assertSame('approved', $p->fresh()->status);

        $this->actingAs($this->holders['D'])->get(route('payroll.workbench.show', $p))
            ->assertInertia(fn (Assert $a) => $a->component('Payroll/Workbench/Period', false)
                ->where('certification.status', 'approved')->where('certification.canSign', true)->where('certification.nextSlots', ['D'])->where('certification.hasPin', true)
                ->has('certification.slots', 5));
    }

    public function test_a_wrong_person_or_wrong_pin_gets_a_plain_422_and_nothing_is_recorded(): void
    {
        $p = $this->setup2();
        $this->actingAs($this->editor())->post(route('payroll.workbench.submit', $p));

        $this->actingAs($this->holders['B'])->postJson(route('payroll.workbench.sign', $p), ['slot' => 'A1', 'pin' => '123456'])->assertStatus(422)->assertJsonStructure(['message']);
        $this->actingAs($this->holders['A1'])->postJson(route('payroll.workbench.sign', $p), ['slot' => 'A1', 'pin' => '999999'])->assertStatus(422)->assertJsonValidationErrors('pin');
        $this->assertSame(0, $p->signatures()->whereNotNull('signed_at')->count());
    }

    public function test_reopen_needs_authority_and_a_reason(): void
    {
        $p = $this->setup2();
        $this->actingAs($this->editor())->post(route('payroll.workbench.submit', $p));

        $this->actingAs($this->editor())->postJson(route('payroll.workbench.reopen', $p), ['reason' => 'Need to fix the BIR'])->assertStatus(422);
        $acct = $this->grant($this->holders['B'], ['payroll.workbench.edit']);
        $this->actingAs($acct)->postJson(route('payroll.workbench.reopen', $p), ['reason' => 'x'])->assertStatus(422);
        $this->actingAs($acct)->post(route('payroll.workbench.reopen', $p), ['reason' => 'Need to fix the BIR'])->assertRedirect()->assertSessionHas('success');
        $this->assertSame('computed', $p->fresh()->status);
    }

    public function test_the_form_prints_in_both_modes_even_before_certification(): void
    {
        $p = $this->setup2();
        $viewer = $this->editor();

        foreach (['blank', 'signed'] as $mode) {
            $r = $this->actingAs($viewer)->get(route('payroll.workbench.form.pdf', [$p, 'mode' => $mode]));
            $r->assertOk();
            $this->assertSame('application/pdf', $r->headers->get('Content-Type'));
        }
        $this->actingAs($viewer)->get(route('payroll.workbench.form.pdf', [$p, 'mode' => 'fancy']))->assertStatus(422);
        $this->actingAs($viewer)->get(route('payroll.workbench.form.xlsx', $p))->assertOk();
    }

    public function test_the_wet_signed_scan_is_validated_stored_on_s3_replaced_and_read_back_through_the_proxy(): void
    {
        Storage::fake('s3');
        $p = $this->setup2();
        $editor = $this->editor();
        $pdf = 'data:application/pdf;base64,'.base64_encode("%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF");

        $this->actingAs($editor)->postJson(route('payroll.workbench.scan.store', $p), ['file_base64' => 'data:application/x-msdownload;base64,'.base64_encode('MZ bad'), 'filename' => 'x.exe'])->assertStatus(422);
        $this->actingAs($editor)->postJson(route('payroll.workbench.scan.store', $p), ['file_base64' => 'not base64 !!', 'filename' => 'x.pdf'])->assertStatus(422);

        $this->actingAs($editor)->postJson(route('payroll.workbench.scan.store', $p), ['file_base64' => $pdf, 'filename' => 'signed.pdf'])->assertOk();
        $first = $p->fresh()->wet_scan_path;
        $this->assertStringStartsWith('payroll/scans/', $first);
        Storage::disk('s3')->assertExists($first);

        $this->travel(2)->seconds();
        $this->actingAs($editor)->postJson(route('payroll.workbench.scan.store', $p), ['file_base64' => $pdf, 'filename' => 'signed2.pdf'])->assertOk();
        $this->assertNotSame($first, $p->fresh()->wet_scan_path);
        Storage::disk('s3')->assertExists($first);                                  // the older file is kept

        $this->actingAs($editor)->get(route('payroll.workbench.scan.show', $p))->assertOk();
        $this->actingAs(User::factory()->create(['account_type' => 'admin']))->get(route('payroll.workbench.scan.show', $p))->assertForbidden();
    }

    public function test_oversized_scans_are_refused(): void
    {
        Storage::fake('s3');
        $p = $this->setup2();
        $big = 'data:application/pdf;base64,'.base64_encode("%PDF-1.4\n".str_repeat('A', 10 * 1024 * 1024 + 10));

        $this->actingAs($this->editor())->postJson(route('payroll.workbench.scan.store', $p), ['file_base64' => $big, 'filename' => 'big.pdf'])->assertStatus(422);
    }

    public function test_release_is_refused_until_paid_then_closes(): void
    {
        $p = $this->setup2();
        $editor = $this->editor();
        $this->actingAs($editor)->post(route('payroll.workbench.release', $p))->assertSessionHas('error');

        $p->update(['status' => 'paid']);
        $this->actingAs($editor)->post(route('payroll.workbench.release', $p))->assertSessionHas('success');
        $this->assertSame('closed', $p->fresh()->status);
    }

    public function test_ors_and_jev_dates_save_only_while_editable(): void
    {
        $p = $this->setup2();
        $editor = $this->editor();

        $this->actingAs($editor)->patch(route('payroll.workbench.update', $p), ['ors_burs_no' => '01-2026-11', 'ors_date' => '2026-11-13', 'jev_no' => 'J-1', 'jev_date' => '2026-11-14'])->assertSessionHasNoErrors();
        $this->assertSame('2026-11-13', $p->fresh()->ors_date->toDateString());

        $p->update(['status' => 'in_certification']);
        $this->actingAs($editor)->patch(route('payroll.workbench.update', $p), ['ors_burs_no' => 'changed'])->assertSessionHas('error');
        $this->assertSame('01-2026-11', $p->fresh()->ors_burs_no);
    }

    public function test_remittance_download_and_signatory_pages_and_permissions(): void
    {
        $p = $this->setup2();
        $viewer = $this->editor();
        $this->actingAs($viewer)->get(route('payroll.reports.remittance', [$p, 'agency' => 'gsis']))->assertOk();
        $this->actingAs($viewer)->get(route('payroll.reports.remittance', [$p, 'agency' => 'sss']))->assertStatus(404);

        $this->actingAs($viewer)->get(route('payroll.signatories.index'))->assertForbidden();
        $admin = $this->grant(User::factory()->create(['account_type' => 'admin']), ['payroll.signatories.manage']);
        $this->actingAs($admin)->get(route('payroll.signatories.index'))
            ->assertInertia(fn (Assert $a) => $a->component('Payroll/Signatories/Index', false)->has('slots', 5));

        $slot = PayrollSignatorySlot::where('code', 'B')->first();
        $this->actingAs($admin)->patch(route('payroll.signatories.update', $slot), ['designation' => 'Accountant III', 'resolver' => 'position', 'resolver_value' => 'Accountant III'])->assertSessionHasNoErrors();
        $this->assertSame('Accountant III', $slot->fresh()->resolver_value);
        $this->actingAs($admin)->patch(route('payroll.signatories.update', $slot), ['resolver' => 'telepathy', 'resolver_value' => 'x'])->assertSessionHasErrors('resolver');
    }
}

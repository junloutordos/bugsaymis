<?php

namespace Tests\Feature\HR;

use App\Models\AuditLog;
use App\Models\HR\LeaveApplication;
use App\Models\HR\LeaveType;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LeaveFilingRulesAdminTest extends TestCase
{
    use RefreshDatabase;

    private function user(array $perms): User
    {
        $role = Role::create(['name' => 'R'.uniqid()]);
        foreach ($perms as $p) {
            $role->permissions()->attach(Permission::firstOrCreate(['name' => $p], ['module' => 'HR', 'description' => $p]));
        }
        $u = User::factory()->create();
        $u->roles()->attach($role);

        return $u->fresh();
    }

    private function type(string $code = 'VL', array $over = []): LeaveType
    {
        return LeaveType::create(array_merge([
            'code' => $code, 'name' => $code.' Leave', 'is_creditable' => false, 'is_deductible' => false,
            'requires_approval' => true, 'with_pay' => true, 'is_active' => true, 'sort_order' => 1,
        ], $over));
    }

    private function payload(array $over = []): array
    {
        return array_merge(['min_days_notice' => 5, 'max_days_after' => 14, 'allows_late_filing' => true, 'allow_date_range' => true, 'counts_calendar_days' => false], $over);
    }

    public function test_the_screen_needs_the_permission(): void
    {
        $this->type();

        $this->actingAs($this->user(['hr.leave.file']))->get(route('hr.leave.rules.index'))->assertForbidden();
        $this->actingAs($this->user(['hr.leave.rules.manage']))->get(route('hr.leave.rules.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('HR/Leave/FilingRules')->has('types', 1)->has('types.0.rule'));
    }

    public function test_saving_changes_the_rule_and_writes_an_audit_entry(): void
    {
        $type = $this->type();

        $this->actingAs($this->user(['hr.leave.rules.manage']))
            ->put(route('hr.leave.rules.update', $type), $this->payload())
            ->assertSessionHasNoErrors();

        $type->refresh();
        $this->assertSame(5, (int) $type->min_days_notice);
        $this->assertSame(14, (int) $type->max_days_after);

        $log = AuditLog::where('action', 'leave.filing_rules.updated')->firstOrFail();
        $this->assertSame(0, (int) $log->old_values['min_days_notice']);
        $this->assertSame(5, (int) $log->new_values['min_days_notice']);
    }

    public function test_saving_without_a_change_writes_no_audit_entry(): void
    {
        $type = $this->type('VL', ['min_days_notice' => 5, 'max_days_after' => 14]);

        $this->actingAs($this->user(['hr.leave.rules.manage']))->put(route('hr.leave.rules.update', $type), $this->payload())->assertSessionHasNoErrors();

        $this->assertSame(0, AuditLog::where('action', 'leave.filing_rules.updated')->count());
    }

    public function test_bad_values_are_refused_and_users_without_the_permission_cannot_save(): void
    {
        $type = $this->type();
        $hr = $this->user(['hr.leave.rules.manage']);

        $this->actingAs($hr)->put(route('hr.leave.rules.update', $type), $this->payload(['min_days_notice' => -1]))->assertSessionHasErrors('min_days_notice');
        $this->actingAs($hr)->put(route('hr.leave.rules.update', $type), $this->payload(['max_days_after' => 9999]))->assertSessionHasErrors('max_days_after');
        $this->actingAs($this->user(['hr.leave.file']))->put(route('hr.leave.rules.update', $type), $this->payload())->assertForbidden();
        $this->assertSame(0, (int) $type->fresh()->min_days_notice);
    }

    public function test_hr_can_choose_the_emergency_setting(): void
    {
        $type = $this->type();
        $hr = $this->user(['hr.leave.rules.manage']);

        $this->actingAs($hr)->put(route('hr.leave.rules.update', $type), $this->payload(['emergency_declaration' => 'optional']))->assertSessionHasNoErrors();
        $this->assertSame('optional', $type->fresh()->emergency_declaration);

        $this->actingAs($hr)->put(route('hr.leave.rules.update', $type), $this->payload(['emergency_declaration' => 'maybe']))->assertSessionHasErrors('emergency_declaration');
    }

    public function test_an_untouched_setting_keeps_following_the_notice_period(): void
    {
        $type = $this->type();   // no notice: the screen shows "off"

        $this->actingAs($this->user(['hr.leave.rules.manage']))
            ->put(route('hr.leave.rules.update', $type), $this->payload(['emergency_declaration' => 'off']))   // HR only changed the notice days
            ->assertSessionHasNoErrors();

        $this->assertNull($type->fresh()->emergency_declaration);
        $this->assertSame('required', $type->fresh()->emergencyMode());
    }

    public function test_recount_command_dry_runs_then_applies_only_to_non_deductible_calendar_types(): void
    {
        $ml = $this->type('ML', ['counts_calendar_days' => true]);
        $deducting = $this->type('XD', ['counts_calendar_days' => true, 'is_deductible' => true]);
        $user = User::factory()->create();
        $dates = ['2026-12-18', '2026-12-19', '2026-12-20', '2026-12-21']; // Fri Sat Sun Mon

        $mk = fn (LeaveType $t) => LeaveApplication::create([
            'user_id' => $user->id, 'leave_type_id' => $t->id, 'date_from' => '2026-12-18', 'date_to' => '2026-12-21',
            'dates' => $dates, 'days_applied' => 2, 'status' => 'approved',
        ]);
        $a = $mk($ml);
        $b = $mk($deducting);

        $this->artisan('leave:recount-calendar-days')->assertSuccessful();
        $this->assertSame(2.0, (float) $a->fresh()->days_applied, 'a dry run writes nothing');

        $this->artisan('leave:recount-calendar-days', ['--apply' => true])->assertSuccessful();
        $this->assertSame(4.0, (float) $a->fresh()->days_applied);
        $this->assertSame(2.0, (float) $b->fresh()->days_applied, 'a type that deducts credits is never touched');
    }
}

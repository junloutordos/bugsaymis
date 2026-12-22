<?php

namespace Tests\Feature\HR;

use App\Models\Division;
use App\Models\HR\LeaveApplication;
use App\Models\HR\LeaveType;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** The employee is told why their leave was declined: required at every stage, kept, notified and shown. */
class LeaveDeclineReasonTest extends TestCase
{
    use RefreshDatabase;

    private const REASON = 'Two others in the division are already on leave on those dates.';

    private User $hr;
    private User $chief;
    private User $director;
    private User $applicant;
    private LeaveType $type;

    protected function setUp(): void
    {
        parent::setUp();

        $this->type = LeaveType::create(['code' => 'VL', 'name' => 'Vacation Leave', 'days_per_year' => 15, 'is_creditable' => true, 'is_deductible' => true, 'requires_approval' => true, 'with_pay' => true, 'applicable_employment_types' => ['permanent'], 'is_active' => true]);
        $this->hr = $this->userWith(['hr.leave.approve', 'hr.leave.view', 'hr.employees.manage']);
        $this->director = $this->userWith(['hr.leave.approve', 'hr.leave.view']);
        $this->director->roles()->attach(Role::firstOrCreate(['name' => 'OCD']));
        $this->chief = $this->userWith(['hr.leave.approve', 'hr.leave.view']);
        $division = Division::create(['division_name' => 'Test Division', 'acronym' => 'TD', 'division_chief_id' => $this->chief->id, 'status' => 'active']);
        $this->applicant = $this->userWith(['hr.leave.view', 'hr.leave.file']);
        $this->applicant->update(['division_id' => $division->id]);
    }

    private function userWith(array $perms): User
    {
        $role = Role::create(['name' => 'R'.uniqid()]);
        foreach ($perms as $p) {
            $role->permissions()->attach(Permission::firstOrCreate(['name' => $p], ['module' => 'HR', 'description' => $p])->id);
        }
        $u = User::factory()->create();
        $u->roles()->attach($role->id);

        return $u->fresh();
    }

    private function leave(string $status): LeaveApplication
    {
        $d = now()->addDays(10)->toDateString();

        return LeaveApplication::create(['user_id' => $this->applicant->id, 'leave_type_id' => $this->type->id, 'date_from' => $d, 'date_to' => $d, 'dates' => [$d], 'days_applied' => 1, 'status' => $status]);
    }

    private function reject(User $by, LeaveApplication $leave, string $stage, ?string $remarks)
    {
        return $this->actingAs($by)->post(route('hr.leave.approve', $leave), ['stage' => $stage, 'action' => 'rejected', 'remarks' => $remarks]);
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> stage => [status the leave sits at, stage, rejecting user key] */
    public static function stages(): array
    {
        return [
            'HR Officer'      => ['pending', 'hr_officer', 'hr'],
            'Division Chief'  => ['hr_verified', 'division_chief', 'chief'],
            'Campus Director' => ['forwarded', 'campus_director', 'director'],
        ];
    }

    #[DataProvider('stages')]
    public function test_rejecting_without_a_reason_is_refused_at_every_stage(string $status, string $stage, string $who): void
    {
        $leave = $this->leave($status);

        foreach ([null, '', '   ', 'too short'] as $remarks) {
            $this->reject($this->{$who}, $leave, $stage, $remarks)->assertSessionHasErrors('remarks');
            $this->assertSame($status, $leave->fresh()->status);
        }
    }

    #[DataProvider('stages')]
    public function test_a_reason_is_saved_and_the_employee_gets_a_bell_that_links_to_the_leave(string $status, string $stage, string $who): void
    {
        $leave = $this->leave($status);

        $this->reject($this->{$who}, $leave, $stage, self::REASON)->assertSessionHasNoErrors();

        $this->assertSame('rejected', $leave->fresh()->status);
        $bells = $this->applicant->notifications;
        $this->assertCount(1, $bells, 'one bell per decline, whichever stage');
        $this->assertSame(self::REASON, $bells[0]->data['remarks']);
        $this->assertSame(route('hr.leave.show', $leave->id), $bells[0]->data['url']);
        $this->assertStringContainsString('Declined', $bells[0]->data['status']);
    }

    public function test_inbox_decline_saves_the_reason_as_the_stage_remarks(): void
    {
        $leave = $this->leave('pending');

        $this->actingAs($this->hr)->post(route('approvals.decline', ['type' => 'leave_applications', 'id' => $leave->id]), ['reason' => self::REASON])
            ->assertSessionHasNoErrors();

        $leave->refresh();
        $this->assertSame('rejected', $leave->status);
        $this->assertSame(self::REASON, $leave->hr_officer_remarks);
    }

    public function test_inbox_decline_needs_a_real_reason(): void
    {
        $leave = $this->leave('pending');

        $this->actingAs($this->hr)->post(route('approvals.decline', ['type' => 'leave_applications', 'id' => $leave->id]), ['reason' => 'no'])
            ->assertSessionHasErrors();
        $this->assertSame('pending', $leave->fresh()->status);
    }

    public function test_the_leave_page_and_list_carry_who_declined_and_why(): void
    {
        $leave = $this->leave('hr_verified');
        $this->reject($this->chief, $leave, 'division_chief', self::REASON);

        $page = $this->actingAs($this->applicant)->get(route('hr.leave.show', $leave))->assertOk()->viewData('page')['props'];
        $this->assertSame('Division Chief', $page['declined']['label']);
        $this->assertSame($this->chief->name, $page['declined']['by']);
        $this->assertSame(self::REASON, $page['declined']['reason']);
        $this->assertNotNull($page['declined']['at']);

        $list = $this->actingAs($this->applicant)->get(route('hr.leave.index'))->assertOk()->viewData('page')['props']['applications']['data'];
        $this->assertSame(self::REASON, $list[0]['decline']['reason']);
    }

    public function test_an_old_decline_without_a_reason_says_so_instead_of_showing_nothing(): void
    {
        $leave = $this->leave('rejected');
        LeaveApplication::whereKey($leave->id)->update(['hr_officer_id' => $this->hr->id, 'hr_officer_action' => 'rejected', 'hr_officer_at' => now(), 'hr_officer_remarks' => null]);

        $page = $this->actingAs($this->applicant)->get(route('hr.leave.show', $leave))->assertOk()->viewData('page')['props'];

        $this->assertSame('HR Officer', $page['declined']['label']);
        $this->assertNull($page['declined']['reason']);
    }

    public function test_an_application_that_was_not_declined_has_no_declined_block(): void
    {
        $leave = $this->leave('pending');

        $page = $this->actingAs($this->applicant)->get(route('hr.leave.show', $leave))->assertOk()->viewData('page')['props'];

        $this->assertNull($page['declined']);
    }
}

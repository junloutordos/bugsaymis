<?php

namespace Tests\Feature\HR;

use App\Models\Division;
use App\Models\GatePass;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The gate pass PDF shows an employee's whereabouts: only the people involved in it may open it. */
class GatePassPdfAccessTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private User $chief;
    private User $unitHead;
    private GatePass $pass;

    protected function setUp(): void
    {
        parent::setUp();
        $this->chief = User::factory()->create();
        $division = Division::create(['division_name' => 'Div', 'acronym' => 'TD', 'division_chief_id' => $this->chief->id, 'status' => 'active']);
        $this->unitHead = User::factory()->create(['division_id' => $division->id]);
        $this->owner = User::factory()->create(['badge_id' => '61001', 'division_id' => $division->id]);
        $this->pass = GatePass::create([
            'controlno' => 'GP-'.uniqid(), 'badgeNumber' => 61001, 'gatepass_type' => 'Personal',
            'gatepass_timeout' => '08:00', 'gatepass_timein' => '12:00', 'gatepass_date' => now()->addDay()->toDateString(),
            'destination' => 'Bank', 'purpose' => 'Errand', 'date_time_approved' => '', 'actual_timeout' => '', 'actual_timein' => '',
            'time_consumed' => '', 'status' => 'Unit Head Pending', 'unit_head_id' => $this->unitHead->id, 'form_rev' => 'rev2',
        ]);
    }

    private function withRole(string $role, array $permissions = []): User
    {
        $user = User::factory()->create();
        $r = Role::firstOrCreate(['name' => $role]);
        foreach ($permissions as $name) {
            $r->permissions()->syncWithoutDetaching([Permission::firstOrCreate(['name' => $name], ['module' => 'HR', 'description' => $name])->id]);
        }
        $user->roles()->attach($r);

        return $user;
    }

    private function open(User $user)
    {
        return $this->actingAs($user)->get(route('gatepass.pdf', $this->pass->id));
    }

    public function test_the_people_involved_can_open_it_at_any_status(): void
    {
        foreach ([$this->owner, $this->chief, $this->unitHead] as $user) {
            $this->open($user)->assertOk();
        }
    }

    public function test_ocd_administrator_and_hr_can_open_it(): void
    {
        $this->open($this->withRole('OCD'))->assertOk();
        $this->open($this->withRole('Administrator'))->assertOk();
        $this->open($this->withRole('HR Force', ['hr.gatepass.cancel.force']))->assertOk();
        $this->open($this->withRole('HR Approve', ['hr.gatepass.approve']))->assertOk();
    }

    public function test_an_unrelated_employee_is_refused(): void
    {
        $this->open(User::factory()->create())->assertForbidden();
    }

    public function test_a_colleague_in_the_same_division_is_refused(): void
    {
        $this->open(User::factory()->create(['division_id' => $this->owner->division_id]))->assertForbidden();
    }

    public function test_the_chief_of_another_division_is_refused(): void
    {
        $other = User::factory()->create();
        Division::create(['division_name' => 'Other', 'acronym' => 'OD', 'division_chief_id' => $other->id, 'status' => 'active']);

        $this->open($other)->assertForbidden();
    }

    public function test_a_guest_is_sent_to_login(): void
    {
        $this->get(route('gatepass.pdf', $this->pass->id))->assertRedirect();
    }

    public function test_a_missing_pass_is_404_even_for_an_administrator(): void
    {
        $this->actingAs($this->withRole('Administrator'))->get(route('gatepass.pdf', 999999))->assertNotFound();
    }
}

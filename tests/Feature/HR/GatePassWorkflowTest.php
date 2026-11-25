<?php

namespace Tests\Feature\HR;

use App\Mail\GatePassCreatedMail;
use App\Models\Division;
use App\Models\GatePass;
use App\Models\Office;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** QMS 4.10: Unit Head recommends → Division Chief approves (final); Campus Director only for a Division Chief's own request. */
class GatePassWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private function user(array $attrs = [], array $permissions = ['hr.gatepass.view'], ?string $roleName = null): User
    {
        $user = User::factory()->create(array_merge(['badge_id' => (string) random_int(100000, 999999)], $attrs));
        $role = Role::create(['name' => $roleName ?? 'GP Role '.uniqid()]);
        foreach ($permissions as $name) {
            $role->permissions()->attach(Permission::firstOrCreate(['name' => $name], ['module' => 'HR', 'description' => $name]));
        }
        $user->roles()->attach($role);

        return $user;
    }

    private function division(?User $chief = null, string $name = null): Division
    {
        return Division::create(['division_name' => $name ?? 'Div '.uniqid(), 'acronym' => 'TD', 'division_chief_id' => $chief?->id, 'status' => 'active']);
    }

    /** A staff member in a division with a chief, optionally with a Unit Head via the Data Management office. */
    private function staff(?User $unitHead = null): array
    {
        $chief = $this->user(['email' => 'chief'.uniqid().'@crc.pshs.edu.ph'], ['hr.gatepass.view', 'hr.gatepass.approve'], 'DivisionChief');
        $division = $this->division($chief);
        $attrs = ['division_id' => $division->id, 'email' => 'staff'.uniqid().'@crc.pshs.edu.ph'];
        if ($unitHead) {
            $attrs['office_id'] = Office::create(['name' => 'Office '.uniqid(), 'division_id' => $division->id, 'unit_head' => $unitHead->id])->id;
        }

        return [$this->user($attrs), $chief, $division];
    }

    private function payload(): array
    {
        return [
            'gatepass_type'    => 'Official Business',
            'gatepass_date'    => now()->addDay()->toDateString(),
            'gatepass_timeout' => '08:00',
            'gatepass_timein'  => '12:00',
            'destination'      => 'DepEd Caraga',
            'purpose'          => 'Submit report',
        ];
    }

    // ── Task 4: filing routes by who the employee reports to ─────────────────

    public function test_staff_with_a_unit_head_goes_to_the_unit_head_first(): void
    {
        Mail::fake();
        $unitHead = $this->user(['email' => 'uh@crc.pshs.edu.ph']);
        [$staff, $chief] = $this->staff($unitHead);

        $res = $this->actingAs($staff)->postJson(route('gatepass.store'), $this->payload())->assertCreated();

        $res->assertJsonPath('row.status', 'Unit Head Pending');
        $gp = GatePass::find($res->json('row.id'));
        $this->assertSame($unitHead->id, (int) $gp->unit_head_id);
        $this->assertSame('rev2', $gp->form_rev);
        Mail::assertSent(GatePassCreatedMail::class, fn ($m) => $m->hasTo('uh@crc.pshs.edu.ph'));
        Mail::assertNotSent(GatePassCreatedMail::class, fn ($m) => $m->hasTo($chief->email));
    }

    public function test_staff_without_a_unit_head_goes_straight_to_the_division_chief(): void
    {
        Mail::fake();
        [$staff, $chief] = $this->staff();

        $res = $this->actingAs($staff)->postJson(route('gatepass.store'), $this->payload())->assertCreated();

        $res->assertJsonPath('row.status', 'Pending');
        $gp = GatePass::find($res->json('row.id'));
        $this->assertNull($gp->unit_head_id);
        $this->assertSame('rev2', $gp->form_rev);
        Mail::assertSent(GatePassCreatedMail::class, fn ($m) => $m->hasTo($chief->email));
    }

    public function test_unit_head_filing_their_own_pass_skips_the_unit_head_step(): void
    {
        Mail::fake();
        $chief = $this->user(['email' => 'c'.uniqid().'@crc.pshs.edu.ph'], ['hr.gatepass.view', 'hr.gatepass.approve'], 'DivisionChief');
        $division = $this->division($chief);
        $head = $this->user(['division_id' => $division->id, 'email' => 'h'.uniqid().'@crc.pshs.edu.ph']);
        $head->update(['office_id' => Office::create(['name' => 'O'.uniqid(), 'division_id' => $division->id, 'unit_head' => $head->id])->id]);

        $this->actingAs($head)->postJson(route('gatepass.store'), $this->payload())
            ->assertCreated()->assertJsonPath('row.status', 'Pending');
    }

    public function test_division_chief_request_goes_to_the_campus_director(): void
    {
        Mail::fake();
        $chief = $this->user(['email' => 'c'.uniqid().'@crc.pshs.edu.ph'], ['hr.gatepass.view', 'hr.gatepass.approve'], 'DivisionChief');
        $this->division($chief);
        $ocd = $this->user(['email' => 'ocd@crc.pshs.edu.ph'], ['hr.gatepass.view'], 'OCD');

        $res = $this->actingAs($chief)->postJson(route('gatepass.store'), $this->payload())->assertCreated();

        $res->assertJsonPath('row.status', 'Division Approved');
        $this->assertSame('rev2', GatePass::find($res->json('row.id'))->form_rev);
        Mail::assertSent(GatePassCreatedMail::class, fn ($m) => $m->hasTo('ocd@crc.pshs.edu.ph'));
    }

    public function test_ocd_division_staff_request_goes_to_the_campus_director(): void
    {
        Mail::fake();
        $division = $this->division(null, 'Office of the Campus Director');
        $staff = $this->user(['division_id' => $division->id]);
        $this->user(['email' => 'ocd@crc.pshs.edu.ph'], ['hr.gatepass.view'], 'OCD');

        $this->actingAs($staff)->postJson(route('gatepass.store'), $this->payload())
            ->assertCreated()->assertJsonPath('row.status', 'Division Approved');
    }
}

<?php

namespace Tests\Feature\ALP;

use App\Models\ALP\AlpProgram;
use App\Models\ALP\AlpProgramCycle;
use App\Models\DigitalSignature;
use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\Designation;
use App\Models\FacultyLoading\DesignationCategory;
use App\Models\FacultyLoading\FacultyLoad;
use App\Models\FacultyLoading\LoadAssignment;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\ApprovalInboxService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** DSA Chief = the ACIDSA designation holder (not the CID Chief role); ALP signing needs a PIN or passkey; ALP is in the Approvals Inbox. */
class AlpApprovalSigningTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Support\AssumesSignatureImage;

    private SchoolYear $sy;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sy = SchoolYear::create(['name' => '2026-2027', 'start_date' => '2026-06-01', 'end_date' => '2027-03-31', 'is_current' => true, 'status' => 'active']);
    }

    private function user(array $perms = [], bool $pin = true, ?string $role = null): User
    {
        $user = User::factory()->create();
        if ($pin) {
            $user->forceFill(['signature_pin' => Hash::make('123456')])->save();
        }
        $roleModel = Role::create(['name' => ($role ?? 'AlpSigner').'_'.uniqid()]);
        if ($role) {
            $roleModel->update(['name' => $role]);
        }
        foreach ($perms as $name) {
            $roleModel->permissions()->attach(Permission::firstOrCreate(['name' => $name], ['module' => 'ALP', 'description' => $name])->id);
        }
        $user->roles()->attach($roleModel->id);

        return $user;
    }

    private function dsaChief(bool $pin = true): User
    {
        $user = $this->user(['alp.view'], $pin);
        $term = AcademicTerm::create(['school_year_id' => $this->sy->id, 'name' => '1st Semester', 'term_type' => '1st_semester', 'start_date' => '2026-06-01', 'end_date' => '2026-12-31', 'is_current' => true]);
        $cat = DesignationCategory::firstOrCreate(['code' => 'SUPV'], ['name' => 'SUPV', 'is_active' => true]);
        $designation = Designation::firstOrCreate(['code' => 'ACIDSA'], ['designation_category_id' => $cat->id, 'section_id' => null, 'name' => 'ACIDSA', 'load_units' => 3, 'assignment_type' => 'admin', 'is_active' => true]);
        $load = FacultyLoad::create(['user_id' => $user->id, 'school_year_id' => $this->sy->id, 'academic_term_id' => $term->id]);
        LoadAssignment::create(['faculty_load_id' => $load->id, 'user_id' => $user->id, 'school_year_id' => $this->sy->id, 'academic_term_id' => $term->id, 'assignment_type' => 'admin', 'section_id' => null, 'load_units' => 3, 'description' => 'ACIDSA', 'designation_id' => $designation->id]);

        return $user;
    }

    private function cycle(string $status, ?User $coordinator = null): AlpProgramCycle
    {
        $program = AlpProgram::create(['code' => 'ALP-'.uniqid(), 'name' => 'Robotics Club', 'status' => 'active']);

        return AlpProgramCycle::create(['alp_program_id' => $program->id, 'school_year_id' => $this->sy->id, 'status' => $status, 'coordinator_id' => $coordinator?->id]);
    }

    private function recommend(User $user, AlpProgramCycle $cycle, array $extra = [])
    {
        return $this->actingAs($user)->post(route('alp.cycles.transition', $cycle->id), ['action' => 'recommend'] + $extra);
    }

    public function test_cid_chief_role_can_no_longer_recommend(): void
    {
        $chief = $this->user(['alp.view', 'alp.approve', 'alp.coordinate'], true, 'CID Chief');
        $cycle = $this->cycle('reviewed');

        $this->recommend($chief, $cycle, ['pin' => '123456'])->assertForbidden();
        $this->assertSame('reviewed', $cycle->fresh()->status);
    }

    public function test_acidsa_holder_recommends_with_pin_and_the_stage_is_signed(): void
    {
        $dsa = $this->dsaChief();
        $cycle = $this->cycle('reviewed');

        $this->recommend($dsa, $cycle, ['pin' => '123456'])->assertSessionHasNoErrors();

        $this->assertSame('recommended', $cycle->fresh()->status);
        $sig = DigitalSignature::where('signable_type', AlpProgramCycle::class)->where('signable_id', $cycle->id)->first();
        $this->assertSame($dsa->id, $sig->signer_id);
        $this->assertSame('acid_student_affairs', $sig->metadata['stage']);
    }

    public function test_signing_without_a_pin_set_is_refused(): void
    {
        $dsa = $this->dsaChief(pin: false);
        $cycle = $this->cycle('reviewed');

        $this->recommend($dsa, $cycle)->assertSessionHasErrors('pin');
        $this->assertSame('reviewed', $cycle->fresh()->status);
    }

    public function test_wrong_pin_and_an_unspent_passkey_are_refused(): void
    {
        $dsa = $this->dsaChief();
        $cycle = $this->cycle('reviewed');

        $this->recommend($dsa, $cycle, ['pin' => '000000'])->assertSessionHasErrors('pin');
        $this->recommend($dsa, $cycle, ['pin' => 'passkey'])->assertSessionHasErrors('pin');
        $this->assertSame('reviewed', $cycle->fresh()->status);
    }

    public function test_returning_a_package_needs_no_pin_and_records_no_signature(): void
    {
        $coordinator = $this->user(['alp.coordinate'], false);
        $cycle = $this->cycle('pending_coordinator', $coordinator);

        $this->actingAs($coordinator)->post(route('alp.cycles.transition', $cycle->id), ['action' => 'return', 'remarks' => 'Missing consent forms'])->assertSessionHasNoErrors();

        $this->assertSame('returned', $cycle->fresh()->status);
        $this->assertSame(0, DigitalSignature::where('signable_type', AlpProgramCycle::class)->count());
    }

    public function test_inbox_lists_the_package_only_for_the_person_it_waits_on(): void
    {
        $dsa = $this->dsaChief();
        $cidChief = $this->user([], true, 'CID Chief');
        $coordinator = $this->user(['alp.coordinate']);
        $this->cycle('reviewed');
        $this->cycle('pending_coordinator', $coordinator);

        $types = fn (User $u) => collect((new ApprovalInboxService($u))->getPendingItems())->keyBy('type');

        $this->assertSame(1, $types($dsa)['alp_cycles']['count']);
        $this->assertSame('Awaiting DSA Chief recommendation', $types($dsa)['alp_cycles']['items'][0]['status']);
        $this->assertFalse($types($cidChief)->has('alp_cycles'));
        $this->assertSame('Awaiting Coordinator review', $types($coordinator)['alp_cycles']['items'][0]['status']);
    }

    public function test_inbox_approve_signs_and_decline_returns_the_package(): void
    {
        $dsa = $this->dsaChief();
        $a = $this->cycle('reviewed');
        $b = $this->cycle('reviewed');

        $this->actingAs($dsa)->post(route('approvals.approve', ['type' => 'alp_cycles', 'id' => $a->id]), ['pin' => '123456'])->assertSessionHasNoErrors();
        $this->assertSame('recommended', $a->fresh()->status);
        $this->assertSame(1, DigitalSignature::where('signable_id', $a->id)->where('signable_type', AlpProgramCycle::class)->count());

        $this->actingAs($dsa)->post(route('approvals.decline', ['type' => 'alp_cycles', 'id' => $b->id]), ['reason' => 'Risk plan incomplete'])->assertSessionHasNoErrors();
        $this->assertSame('returned', $b->fresh()->status);
    }

    public function test_inbox_approve_is_refused_for_someone_the_package_is_not_waiting_on(): void
    {
        $cidChief = $this->user([], true, 'CID Chief');
        $cycle = $this->cycle('reviewed');

        $this->actingAs($cidChief)->post(route('approvals.approve', ['type' => 'alp_cycles', 'id' => $cycle->id]), ['pin' => '123456'])->assertForbidden();
        $this->assertSame('reviewed', $cycle->fresh()->status);
    }
}

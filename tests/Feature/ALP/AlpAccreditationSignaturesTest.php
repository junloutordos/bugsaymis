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
use App\Services\ALP\AlpPdfService;
use App\Services\ApprovalInboxService;
use App\Services\DigitalSignatureService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** The QMS package of an accredited ALP carries the Director's and ACIDSA's own signatures. */
class AlpAccreditationSignaturesTest extends TestCase
{
    use \Tests\Support\AssumesSignerPin;

    use RefreshDatabase;

    private SchoolYear $sy;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sy = SchoolYear::create(['name' => '2026-2027', 'start_date' => '2026-06-01', 'end_date' => '2027-03-31', 'is_current' => true, 'status' => 'active']);
    }

    private function user(string $name, ?string $role = null): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['signature_pin' => Hash::make('123456')])->save();
        $own = Role::create(['name' => 'Alp_'.uniqid()]);
        $own->permissions()->attach(Permission::firstOrCreate(['name' => 'alp.view'], ['module' => 'ALP', 'description' => 'alp.view'])->id);
        $user->roles()->attach($own->id);
        if ($role) {
            $user->roles()->attach(Role::firstOrCreate(['name' => $role])->id);
        }

        return $user->fresh();
    }

    private function acidsa(): User
    {
        $user = $this->user('Dina Student-Affairs');
        $term = AcademicTerm::create(['school_year_id' => $this->sy->id, 'name' => '1st Semester', 'term_type' => '1st_semester', 'start_date' => '2026-06-01', 'end_date' => '2026-12-31', 'is_current' => true]);
        $cat = DesignationCategory::firstOrCreate(['code' => 'SUPV'], ['name' => 'SUPV', 'is_active' => true]);
        $designation = Designation::firstOrCreate(['code' => 'ACIDSA'], ['designation_category_id' => $cat->id, 'name' => 'ACIDSA', 'load_units' => 3, 'assignment_type' => 'admin', 'is_active' => true]);
        $load = FacultyLoad::create(['user_id' => $user->id, 'school_year_id' => $this->sy->id, 'academic_term_id' => $term->id]);
        LoadAssignment::create(['faculty_load_id' => $load->id, 'user_id' => $user->id, 'school_year_id' => $this->sy->id, 'academic_term_id' => $term->id, 'assignment_type' => 'admin', 'load_units' => 3, 'description' => 'ACIDSA', 'designation_id' => $designation->id]);

        return $user;
    }

    private function cycle(string $status): AlpProgramCycle
    {
        $program = AlpProgram::create(['code' => 'ALP-'.uniqid(), 'name' => 'Sigalab', 'status' => 'active']);

        return AlpProgramCycle::create(['alp_program_id' => $program->id, 'school_year_id' => $this->sy->id, 'status' => $status]);
    }

    private function signed(AlpProgramCycle $cycle, User $user, string $stage): void
    {
        app(DigitalSignatureService::class)->sign($user, AlpProgramCycle::class, $cycle->id, 'x', 'x', ['stage' => $stage]);
    }

    private function dates(AlpProgramCycle $cycle): array
    {
        return array_keys(array_filter(app(AlpPdfService::class)->resolveSignatureDates($cycle->fresh())));
    }

    private function act(User $user, AlpProgramCycle $cycle, string $action)
    {
        return $this->actingAs($user)->post(route('alp.cycles.transition', $cycle->id), ['action' => $action, 'pin' => '123456']);
    }

    public function test_the_directors_second_account_signature_prints_under_that_accounts_name(): void
    {
        $this->user('Personal Account', 'OCD');
        $office = $this->user('Office Account', 'OCD');
        $cycle = $this->cycle('accredited');
        $this->signed($cycle, $office, 'campus_director');

        $this->assertContains('campus_director', $this->dates($cycle));
        $this->assertStringContainsStringIgnoringCase('Office Account', app(AlpPdfService::class)->resolveSignatories($cycle->fresh())['campus_director']);
    }

    public function test_a_signature_from_an_account_without_the_ocd_role_never_prints_as_the_director(): void
    {
        $this->user('Director', 'OCD');
        $cycle = $this->cycle('accredited');
        $this->signed($cycle, $this->user('Someone Else'), 'campus_director');

        $this->assertNotContains('campus_director', $this->dates($cycle));
    }

    public function test_an_administrator_can_neither_recommend_nor_accredit_for_them(): void
    {
        $admin = $this->user('Admin', 'Administrator');
        $reviewed = $this->cycle('reviewed');
        $recommended = $this->cycle('recommended');

        $this->act($admin, $reviewed, 'recommend')->assertForbidden();
        $this->act($admin, $recommended, 'approve')->assertForbidden();
        $this->actingAs($admin)->post(route('approvals.approve', ['type' => 'alp_cycles', 'id' => $reviewed->id]), ['pin' => '123456'])->assertForbidden();
        $this->assertSame(0, DigitalSignature::count());
    }

    public function test_acidsa_signs_a_missing_recommendation_once_and_the_alp_stays_accredited(): void
    {
        $dsa = $this->acidsa();
        $director = $this->user('Director', 'OCD');
        $cycle = $this->cycle('accredited');
        $this->signed($cycle, $director, 'acid_student_affairs'); // signed for ACIDSA by the wrong account

        $items = fn () => collect((new ApprovalInboxService($dsa, personal: true))->getPendingItems())->firstWhere('type', 'alp_cycles')['items'] ?? [];
        $this->assertSame([$cycle->id], array_column($items(), 'id'));
        $this->assertFalse($items()[0]['can_decline']);

        $this->actingAs($dsa)->post(route('approvals.approve', ['type' => 'alp_cycles', 'id' => $cycle->id]), ['pin' => '123456'])->assertSessionHasNoErrors();

        $this->assertSame('accredited', $cycle->fresh()->status);
        $this->assertContains('dsa_chief', $this->dates($cycle));
        $this->assertSame([], $items());
        $this->act($dsa, $cycle, 'late_recommend')->assertForbidden();
    }

    public function test_only_acidsa_may_sign_late_and_only_where_the_signature_is_missing(): void
    {
        $dsa = $this->acidsa();
        $director = $this->user('Director', 'OCD');
        $missing = $this->cycle('accredited');
        $complete = $this->cycle('accredited');
        $this->signed($complete, $dsa, 'acid_student_affairs');

        $this->act($director, $missing, 'late_recommend')->assertForbidden();
        $this->actingAs($director)->post(route('approvals.approve', ['type' => 'alp_cycles', 'id' => $missing->id]), ['pin' => '123456'])->assertForbidden();
        $this->act($dsa, $complete, 'late_recommend')->assertForbidden();
        $this->actingAs($dsa)->post(route('approvals.decline', ['type' => 'alp_cycles', 'id' => $missing->id]), ['reason' => 'no']);
        $this->assertSame('accredited', $missing->fresh()->status);
    }
}

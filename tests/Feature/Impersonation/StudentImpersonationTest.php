<?php

namespace Tests\Feature\Impersonation;

use App\Models\AuditLog;
use App\Models\Role;
use App\Models\Student;
use App\Models\StudentAuditLog;
use App\Models\User;
use App\Services\StudentAuditLogger;
use Carbon\Carbon;
use Database\Seeders\ImpersonationPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class StudentImpersonationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private Student $student;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ImpersonationPermissionSeeder::class);

        $this->admin = User::factory()->create();
        $this->admin->roles()->attach(Role::firstOrCreate(['name' => 'Administrator'])->id);

        // `students` is a legacy table that is not rolled back between tests, so clean up our own rows.
        DB::table('students')->where('pisaysystemID', 'like', 'ZZ-IMP-%')->delete();

        $id = DB::table('students')->insertGetId([
            'lastname' => 'ZZIMPTEST', 'firstname' => 'JUAN', 'batch' => '2029',
            'pisaysystemID' => 'ZZ-IMP-0001', 'student_email' => 'zzimptest@crc.pshs.edu.ph', 'status' => 'Enrolled',
        ]);
        $this->student = Student::find($id);

        Route::middleware(['web', 'student.portal'])->get('/_imp/student-probe', fn () => 'ok')->name('imp.student-probe');
    }

    protected function tearDown(): void
    {
        DB::table('students')->where('pisaysystemID', 'like', 'ZZ-IMP-%')->delete();
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function startStudent(?Student $s = null)
    {
        return $this->actingAs($this->admin)
            ->postJson(route('impersonate.student.start'), ['student_id' => ($s ?? $this->student)->id, 'reason' => 'Portal bug repro']);
    }

    public function test_start_opens_the_portal_as_that_student_without_a_google_link(): void
    {
        $this->startStudent()->assertOk()->assertJsonPath('redirect', route('student-portal.dashboard'));

        $this->assertSame('ZZ-IMP-0001', session('student_pisaysystemID'));
        $this->assertSame($this->admin->id, (int) session('student_impersonated_by'));
        $this->assertAuthenticatedAs($this->admin);
        $this->get('/_imp/student-probe')->assertOk();
    }

    public function test_an_ordinary_student_session_with_a_missing_google_link_is_still_ended(): void
    {
        $this->withSession([
            'student_pisaysystemID' => 'ZZ-IMP-0001', 'student_google_email' => 'x@crc.pshs.edu.ph',
        ])->get('/_imp/student-probe')->assertRedirect(route('student-portal.login'));
    }

    public function test_withdrawn_students_cannot_be_viewed(): void
    {
        DB::table('students')->where('id', $this->student->id)->update(['status' => 'Withdrawn']);

        $this->startStudent()->assertStatus(422)->assertJsonValidationErrors('student_id');
        $this->assertNull(session('student_pisaysystemID'));
    }

    public function test_a_student_withdrawn_mid_session_ends_the_view_and_returns_the_admin(): void
    {
        $this->startStudent()->assertOk();
        DB::table('students')->where('id', $this->student->id)->update(['status' => 'Withdrawn']);

        $this->get('/_imp/student-probe')->assertRedirect(route('dashboard'));

        $this->assertNull(session('student_pisaysystemID'));
        $this->assertNull(session('student_impersonated_by'));
        $this->assertAuthenticatedAs($this->admin);
    }

    public function test_expiry_clears_the_student_keys(): void
    {
        $this->startStudent()->assertOk();
        Carbon::setTestNow(now()->addMinutes(61));

        $this->get('/_imp/student-probe')->assertRedirect(route('dashboard'));

        $this->assertNull(session('student_pisaysystemID'));
        $this->assertTrue(AuditLog::where('action', 'impersonation.expired')->exists());
    }

    public function test_leave_ends_the_view_and_goes_back_to_the_admin_area(): void
    {
        $this->startStudent()->assertOk();

        $this->postJson(route('impersonate.leave'))->assertOk()->assertJsonPath('redirect', route('impersonate.index'));

        $this->assertNull(session('student_pisaysystemID'));
        $this->assertNull(session('impersonator_id'));
        $this->assertAuthenticatedAs($this->admin);
        $this->assertTrue(AuditLog::where('action', 'impersonation.ended')->exists());
    }

    public function test_the_portal_sign_out_button_ends_the_view_instead_of_stranding_the_admin(): void
    {
        $this->startStudent()->assertOk();

        $this->post(route('student-portal.logout'))->assertRedirect(route('impersonate.index'));

        $this->assertNull(session('impersonator_id'));
        $this->assertAuthenticatedAs($this->admin);
    }

    public function test_actions_in_the_portal_are_audited_against_the_student_and_the_admin(): void
    {
        $this->startStudent()->assertOk();

        $log = StudentAuditLogger::log(['category' => 'write', 'action' => 'profile.save'], request());

        $this->assertSame($this->admin->id, (int) $log->impersonator_id);
        $this->assertSame('student', $log->actor_type);
        $started = AuditLog::where('action', 'impersonation.started')->firstOrFail();
        $this->assertSame('student', $started->new_values['kind']);
        $this->assertSame($this->admin->id, (int) $started->user_id);
    }

    public function test_cannot_start_a_student_view_while_viewing_as_an_employee(): void
    {
        $emp = User::factory()->create();
        $emp->roles()->attach(Role::firstOrCreate(['name' => 'Staff'])->id);
        $this->actingAs($this->admin)->postJson(route('impersonate.start'), ['user_id' => $emp->id, 'reason' => 'employee first'])->assertOk();

        $this->postJson(route('impersonate.student.start'), ['student_id' => $this->student->id, 'reason' => 'then a student'])->assertForbidden();
    }

    public function test_only_administrators_can_start(): void
    {
        $staff = User::factory()->create();
        $staff->roles()->attach(Role::firstOrCreate(['name' => 'Staff'])->id);

        $this->actingAs($staff)->postJson(route('impersonate.student.start'), ['student_id' => $this->student->id, 'reason' => 'curious'])->assertForbidden();
    }

    public function test_blocked_portal_action_is_refused_while_viewing_as_a_student(): void
    {
        $this->startStudent()->assertOk();

        $this->postJson(route('student-portal.link.submit'))->assertForbidden();
    }

    public function test_students_appear_in_candidates_and_the_student_role_preview(): void
    {
        $this->actingAs($this->admin);

        $rows = $this->getJson(route('impersonate.candidates', ['q' => 'ZZIMPTEST']))->assertOk()->json('data');
        $this->assertSame(['student'], collect($rows)->pluck('kind')->unique()->values()->all());
        $this->assertSame($this->student->id, $rows[0]['id']);

        // Other tests leave student rows behind (legacy table), so only the shape is stable here.
        $this->getJson(route('impersonate.role-preview', ['role' => 'Student']))
            ->assertOk()->assertJsonPath('data.kind', 'student')->assertJsonPath('data.roles.0', 'Student');
    }
}

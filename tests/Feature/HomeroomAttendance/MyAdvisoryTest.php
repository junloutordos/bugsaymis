<?php

namespace Tests\Feature\HomeroomAttendance;

use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\Designation;
use App\Models\FacultyLoading\DesignationCategory;
use App\Models\FacultyLoading\FacultyLoad;
use App\Models\FacultyLoading\LoadAssignment;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\FacultyLoading\Section;
use App\Models\Permission;
use App\Models\Registrar\StudentEnrollment;
use App\Models\Role;
use App\Models\Student;
use App\Models\User;
use App\Services\HomeroomAttendance\RosterService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * "My Advisory" — a read-only page for an adviser to see the roster and
 * basic info of students under their own homeroom advisory section(s) only.
 * Deliberately narrower than the rest of Homeroom Attendance: a grade-wide
 * COORD-* coordinator can take/review attendance for a whole grade range,
 * but "My Advisory" only ever shows the section(s) they are literally the
 * assigned adviser of (see AdvisoryScheduleScopeServiceTest).
 */
class MyAdvisoryTest extends TestCase
{
    use RefreshDatabase;

    private SchoolYear $sy;

    private AcademicTerm $term;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sy = SchoolYear::create([
            'name' => '2025-2026', 'start_date' => '2025-08-01', 'end_date' => '2026-06-30',
            'is_current' => true, 'status' => 'active',
        ]);
        $this->term = AcademicTerm::create([
            'school_year_id' => $this->sy->id, 'name' => '1st Semester', 'term_type' => '1st_semester',
            'start_date' => '2025-08-01', 'end_date' => '2025-12-31', 'is_current' => true,
        ]);
    }

    private function makeSection(array $overrides = []): Section
    {
        return Section::create(array_merge([
            'levelid' => 8, 'sectionname' => 'Emerald-'.uniqid(), 'syid' => $this->sy->id,
            'school_year_id' => $this->sy->id, 'is_active' => true,
        ], $overrides));
    }

    private function assignAdviser(User $user, Section $section, string $categoryCode = 'HR_ADV'): LoadAssignment
    {
        $category = DesignationCategory::firstOrCreate(
            ['code' => $categoryCode],
            ['name' => $categoryCode, 'is_active' => true],
        );
        $designation = Designation::create([
            'designation_category_id' => $category->id, 'section_id' => $section->id,
            'code' => 'HRA-'.uniqid(), 'name' => 'HR Adviser', 'load_units' => 3,
            'assignment_type' => 'admin', 'is_active' => true,
        ]);
        $facultyLoad = FacultyLoad::create([
            'user_id' => $user->id, 'school_year_id' => $this->sy->id, 'academic_term_id' => $this->term->id,
        ]);

        return LoadAssignment::create([
            'faculty_load_id' => $facultyLoad->id, 'user_id' => $user->id,
            'school_year_id' => $this->sy->id, 'academic_term_id' => $this->term->id,
            'assignment_type' => 'admin', 'section_id' => $section->id, 'load_units' => 3,
            'description' => 'HR Adviser', 'designation_id' => $designation->id,
        ]);
    }

    private function assignGradeWideCoordinator(User $user, string $code): LoadAssignment
    {
        $category = DesignationCategory::firstOrCreate(
            ['code' => 'COORD'],
            ['name' => 'COORD', 'is_active' => true],
        );
        $designation = Designation::create([
            'designation_category_id' => $category->id, 'section_id' => null,
            'code' => $code, 'name' => 'HR Coordinator', 'load_units' => 3,
            'assignment_type' => 'admin', 'is_active' => true,
        ]);
        $facultyLoad = FacultyLoad::create([
            'user_id' => $user->id, 'school_year_id' => $this->sy->id, 'academic_term_id' => $this->term->id,
        ]);

        return LoadAssignment::create([
            'faculty_load_id' => $facultyLoad->id, 'user_id' => $user->id,
            'school_year_id' => $this->sy->id, 'academic_term_id' => $this->term->id,
            'assignment_type' => 'admin', 'section_id' => null, 'load_units' => 3,
            'description' => 'HR Coordinator', 'designation_id' => $designation->id,
        ]);
    }

    private function makeStudent(array $overrides = []): Student
    {
        $id = DB::table('students')->insertGetId(array_merge([
            'lastname' => 'Doe', 'firstname' => 'Jane', 'middlename' => '', 'sex' => 'F', 'batch' => '2026',
        ], $overrides));

        return Student::find($id);
    }

    private function enroll(Student $student, Section $section): StudentEnrollment
    {
        return StudentEnrollment::create([
            'student_id' => $student->id, 'section_id' => $section->id,
            'school_year_id' => $this->sy->id, 'status' => 'enrolled',
            'grade_level' => $section->levelid, 'enrollment_date' => '2025-08-01',
        ]);
    }

    private function grantHomeroomLogPermission(User $user): void
    {
        $permission = Permission::firstOrCreate(
            ['name' => 'homeroom-attendance.log'],
            ['module' => 'Homeroom Attendance', 'description' => 'Take homeroom attendance'],
        );
        $role = Role::create(['name' => 'HomeroomAdviser_'.uniqid()]);
        $role->permissions()->attach($permission->id);
        $user->roles()->attach($role->id);
    }

    // ── RosterService::myAdvisorySections() ─────────────────────────────────

    public function test_my_advisory_sections_returns_only_the_advisers_own_section(): void
    {
        $adviser = User::factory()->create();
        $ownSection = $this->makeSection(['sectionname' => 'Own-'.uniqid()]);
        $otherSection = $this->makeSection(['sectionname' => 'Other-'.uniqid()]);
        $this->assignAdviser($adviser, $ownSection);

        $sections = app(RosterService::class)->myAdvisorySections($adviser, $this->term->id, $this->sy->id);

        $this->assertCount(1, $sections);
        $this->assertSame($ownSection->id, $sections->first()->id);
    }

    public function test_my_advisory_sections_excludes_grade_wide_coordinator_range(): void
    {
        $coordinator = User::factory()->create();
        $this->makeSection(['levelid' => 8]);
        $this->makeSection(['levelid' => 8]);
        $this->assignGradeWideCoordinator($coordinator, 'COORD-HRG8');

        $sections = app(RosterService::class)->myAdvisorySections($coordinator, $this->term->id, $this->sy->id);

        $this->assertCount(0, $sections);
    }

    public function test_my_advisory_sections_empty_for_user_with_no_advisory(): void
    {
        $user = User::factory()->create();

        $sections = app(RosterService::class)->myAdvisorySections($user, $this->term->id, $this->sy->id);

        $this->assertCount(0, $sections);
    }

    // ── MyAdvisoryController@index ───────────────────────────────────────────

    public function test_adviser_sees_their_advisory_students(): void
    {
        $adviser = User::factory()->create();
        $this->grantHomeroomLogPermission($adviser);
        $section = $this->makeSection();
        $this->assignAdviser($adviser, $section);
        $student = $this->makeStudent(['lastname' => 'Cruz', 'firstname' => 'Juan', 'lrn' => '123456789012']);
        $this->enroll($student, $section);

        $response = $this->actingAs($adviser)->get(route('homeroom-attendance.my-advisory'));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('HomeroomAttendance/MyAdvisory')
            ->has('sections', 1)
            ->has('roster.0.students', 1)
            ->where('roster.0.students.0.student_id', $student->id)
            ->where('roster.0.students.0.lrn', '123456789012')
        );
    }

    public function test_adviser_sees_the_students_full_profile(): void
    {
        $adviser = User::factory()->create();
        $this->grantHomeroomLogPermission($adviser);
        $section = $this->makeSection();
        $this->assignAdviser($adviser, $section);
        $student = $this->makeStudent([
            'nickname' => 'Jan', 'birthplace' => 'Butuan City', 'pisaysystemID' => 'PS123456789',
            'status' => 'active', 'nationality' => 'Filipino', 'studentcitizenship' => 'Filipino',
            'ethnic' => 'Manobo', 'studentcontact' => '09171234567', 'student_email' => 'jane@example.com',
            'district' => 'District 1', 'region' => 'Region XIII', 'homeaddresstype' => 'Owned',
            'mother_name' => 'Maria Doe', 'moccupation' => 'Teacher', 'mcompany' => 'DepEd',
            'memailaddress' => 'maria@example.com', 'mcpno' => '09170000001',
            'father_name' => 'Jose Doe', 'foccupation' => 'Engineer', 'fcompany' => 'DPWH',
            'femailaddress' => 'jose@example.com', 'fcpno' => '09170000002',
            'parentsstatus' => 'Married', 'dormer' => 'No',
            'relation1' => 'Mother', 'contact_address1' => 'Butuan City',
            'contactperson2' => 'Jose Doe', 'relation2' => 'Father', 'contactno2' => '09170000002',
            'elemschool' => 'Butuan Central Elementary School', 'schooltype' => 'Public',
            'math' => 90, 'verbal' => 88, 'science' => 92, 'abtract' => 85,
            'remarks' => 'No known allergies.',
        ]);
        $this->enroll($student, $section);

        $response = $this->actingAs($adviser)->get(route('homeroom-attendance.my-advisory'));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('HomeroomAttendance/MyAdvisory')
            ->where('roster.0.students.0.nickname', 'Jan')
            ->where('roster.0.students.0.birthplace', 'Butuan City')
            ->where('roster.0.students.0.pshs_system_id', 'PS123456789')
            ->where('roster.0.students.0.status', 'active')
            ->where('roster.0.students.0.nationality', 'Filipino')
            ->where('roster.0.students.0.ethnic_group', 'Manobo')
            ->where('roster.0.students.0.contact.student_contact_no', '09171234567')
            ->where('roster.0.students.0.contact.student_email', 'jane@example.com')
            ->where('roster.0.students.0.contact.district', 'District 1')
            ->where('roster.0.students.0.mother.name', 'Maria Doe')
            ->where('roster.0.students.0.mother.occupation', 'Teacher')
            ->where('roster.0.students.0.father.name', 'Jose Doe')
            ->where('roster.0.students.0.father.company', 'DPWH')
            ->where('roster.0.students.0.parents_status', 'Married')
            ->where('roster.0.students.0.dormer', 'No')
            ->where('roster.0.students.0.guardians.0.relation', 'Mother')
            ->where('roster.0.students.0.guardians.1.name', 'Jose Doe')
            ->where('roster.0.students.0.academic_background.elementary_school', 'Butuan Central Elementary School')
            ->where('roster.0.students.0.academic_background.entrance_exam.math', 90)
            ->where('roster.0.students.0.remarks', 'No known allergies.')
        );
    }

    public function test_coordinator_without_own_advisory_cannot_see_grade_wide_students_here(): void
    {
        $coordinator = User::factory()->create();
        $this->grantHomeroomLogPermission($coordinator);
        $section = $this->makeSection();
        $student = $this->makeStudent();
        $this->enroll($student, $section);
        $this->assignGradeWideCoordinator($coordinator, 'COORD-HRG'.$section->levelid);

        $response = $this->actingAs($coordinator)->get(route('homeroom-attendance.my-advisory'));

        $response->assertForbidden();
    }

    public function test_user_with_no_advisory_section_gets_403(): void
    {
        $user = User::factory()->create();
        $this->grantHomeroomLogPermission($user);

        $response = $this->actingAs($user)->get(route('homeroom-attendance.my-advisory'));

        $response->assertForbidden();
    }
}

<?php

namespace Tests\Feature\HomeroomAttendance;

use App\Models\FacultyLoading\Designation;
use App\Models\FacultyLoading\DesignationCategory;
use App\Models\FacultyLoading\FacultyLoad;
use App\Models\FacultyLoading\LoadAssignment;
use App\Models\FacultyLoading\Section;
use App\Models\HomeroomAttendance\AdmissionSlip;
use App\Models\HomeroomAttendance\AdmissionSlipRequest;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\HomeroomAttendance\Concerns\BuildsHomeroomFixtures;
use Tests\TestCase;

/**
 * "My Advisory → Admission Slips" — read-only list of the Class Admission
 * Slips (and still-pending student requests) for the adviser's OWN section(s).
 */
class MyAdvisoryAdmissionSlipsTest extends TestCase
{
    use BuildsHomeroomFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpHomeroom();
        Storage::fake('s3');
    }

    private function makeAdviser(Section $section): User
    {
        $adviser = User::factory()->create();

        $permission = Permission::firstOrCreate(
            ['name' => 'homeroom-attendance.log'],
            ['module' => 'Homeroom Attendance', 'description' => 'Take homeroom attendance'],
        );
        $role = Role::create(['name' => 'HomeroomAdviser_'.uniqid()]);
        $role->permissions()->attach($permission->id);
        $adviser->roles()->attach($role->id);

        $category = DesignationCategory::firstOrCreate(['code' => 'HR_ADV'], ['name' => 'HR_ADV', 'is_active' => true]);
        $designation = Designation::create([
            'designation_category_id' => $category->id, 'section_id' => $section->id,
            'code' => 'HRA-'.uniqid(), 'name' => 'HR Adviser', 'load_units' => 3,
            'assignment_type' => 'admin', 'is_active' => true,
        ]);
        $facultyLoad = FacultyLoad::create([
            'user_id' => $adviser->id, 'school_year_id' => $this->sy->id, 'academic_term_id' => $this->term->id,
        ]);
        LoadAssignment::create([
            'faculty_load_id' => $facultyLoad->id, 'user_id' => $adviser->id,
            'school_year_id' => $this->sy->id, 'academic_term_id' => $this->term->id,
            'assignment_type' => 'admin', 'section_id' => $section->id, 'load_units' => 3,
            'description' => 'HR Adviser', 'designation_id' => $designation->id,
        ]);

        return $adviser;
    }

    private function makeSlip(Student $student, Section $section, array $overrides = []): AdmissionSlip
    {
        return AdmissionSlip::create(array_merge([
            'student_id' => $student->id,
            'section_id' => $section->id,
            'infraction_date' => '2026-08-12',
            'infraction_type' => 'absence',
            'excused_status' => 'excused',
            'reason' => 'Fever',
            'issued_by' => $this->makeRegistrar()->id,
            'issued_at' => now(),
            'subjects_snapshot' => [['subject_name' => 'Math 8', 'teacher_id' => 1]],
        ], $overrides));
    }

    public function test_adviser_sees_only_slips_of_their_own_section(): void
    {
        $adviser = $this->makeAdviser($this->section);
        $otherSection = $this->makeSection('Other-'.uniqid());

        $mine = $this->makeSlip($this->makeStudent(), $this->section);
        $this->makeSlip($this->makeStudent(), $otherSection);

        $this->actingAs($adviser)
            ->get(route('homeroom-attendance.my-advisory.admission-slips'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('HomeroomAttendance/MyAdvisoryAdmissionSlips')
                ->has('issued', 1)
                ->where('issued.0.id', $mine->id)
                ->where('issued.0.excused_status', 'excused')
                ->where('issued.0.subjects.0', 'Math 8')
                ->where('issued.0.print_url', route('homeroom-attendance.admission-slips.print', $mine))
            );
    }

    public function test_supporting_document_url_is_exposed_and_downloadable_by_the_adviser(): void
    {
        $adviser = $this->makeAdviser($this->section);
        $student = $this->makeStudent();
        $key = 'admission-slips/'.$student->id.'/cert.pdf';
        Storage::disk('s3')->put($key, '%PDF-1.4 test');
        $slip = $this->makeSlip($student, $this->section, [
            'attachment_type' => 'medical_certificate',
            'supporting_document_path' => $key,
            'notified_user_ids' => [$adviser->id],
        ]);

        $this->actingAs($adviser)
            ->get(route('homeroom-attendance.my-advisory.admission-slips'))
            ->assertInertia(fn ($page) => $page
                ->where('issued.0.attachment_type_label', 'Medical Certificate')
                ->where('issued.0.document_url', route('homeroom-attendance.admission-slips.document', $slip))
            );

        $this->actingAs($adviser)
            ->get(route('homeroom-attendance.admission-slips.document', $slip))
            ->assertOk();
    }

    public function test_pending_student_requests_for_the_section_are_listed_without_document_link(): void
    {
        $adviser = $this->makeAdviser($this->section);
        $otherSection = $this->makeSection('Other-'.uniqid());
        $student = $this->makeStudent();

        $request = AdmissionSlipRequest::create([
            'student_id' => $student->id, 'section_id' => $this->section->id, 'school_year_id' => $this->sy->id,
            'items' => [['type' => 'homeroom', 'reference_id' => 1, 'date' => '2026-08-12', 'infraction_type' => 'absence']],
            'reason' => 'Fever', 'attachment_type' => 'medical_certificate',
            'supporting_document_path' => 'x/y.pdf', 'status' => 'pending',
        ]);
        AdmissionSlipRequest::create([
            'student_id' => $this->makeStudent()->id, 'section_id' => $otherSection->id, 'school_year_id' => $this->sy->id,
            'items' => [], 'reason' => 'Other', 'status' => 'pending',
        ]);
        AdmissionSlipRequest::create([
            'student_id' => $student->id, 'section_id' => $this->section->id, 'school_year_id' => $this->sy->id,
            'items' => [], 'reason' => 'Done', 'status' => 'approved',
        ]);

        $this->actingAs($adviser)
            ->get(route('homeroom-attendance.my-advisory.admission-slips'))
            ->assertInertia(fn ($page) => $page
                ->has('requests', 1)
                ->where('requests.0.id', $request->id)
                ->where('requests.0.items.0.label', 'Absence')
                ->missing('requests.0.document_url')
            );
    }

    public function test_user_with_no_advisory_section_gets_403(): void
    {
        $user = User::factory()->create();
        $permission = Permission::firstOrCreate(
            ['name' => 'homeroom-attendance.log'],
            ['module' => 'Homeroom Attendance', 'description' => 'Take homeroom attendance'],
        );
        $role = Role::create(['name' => 'NoAdvisory_'.uniqid()]);
        $role->permissions()->attach($permission->id);
        $user->roles()->attach($role->id);

        $this->actingAs($user)
            ->get(route('homeroom-attendance.my-advisory.admission-slips'))
            ->assertForbidden();
    }

    public function test_user_without_homeroom_log_permission_is_forbidden(): void
    {
        $this->actingAs(User::factory()->create())
            ->get(route('homeroom-attendance.my-advisory.admission-slips'))
            ->assertForbidden();
    }
}

<?php

namespace Tests\Feature\HomeroomAttendance;

use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\Designation;
use App\Models\FacultyLoading\DesignationCategory;
use App\Models\FacultyLoading\FacultyLoad;
use App\Models\FacultyLoading\LoadAssignment;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\FacultyLoading\Section;
use App\Models\HomeroomAttendance\MonthlyReport;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\HomeroomAttendance\MonthlyReportPdfService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\TestCase;

/** ERR-2026-0193: the printed Record on Attendance and Punctuality must name the adviser and coordinator even on a draft. */
class MonthlyReportPrintSignatoriesTest extends TestCase
{
    use RefreshDatabase;

    private SchoolYear $sy;
    private AcademicTerm $term;
    private Section $section;
    private User $adviser;
    private User $coordinator;
    private MonthlyReport $report;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sy = SchoolYear::create([
            'name' => '2025-2026', 'start_date' => '2025-08-01', 'end_date' => '2026-06-30', 'is_current' => true, 'status' => 'active',
        ]);
        $this->term = AcademicTerm::create([
            'school_year_id' => $this->sy->id, 'name' => '1st Semester', 'term_type' => '1st_semester',
            'start_date' => '2025-08-01', 'end_date' => '2025-12-31', 'is_current' => true,
        ]);
        $this->section = Section::create([
            'levelid' => 8, 'sectionname' => 'Sec-'.uniqid(), 'syid' => $this->sy->id, 'school_year_id' => $this->sy->id, 'is_active' => true,
        ]);

        $this->adviser = User::factory()->create(['name' => 'Mordeno, Patricia']);
        $this->designate($this->adviser, $this->section, 'HR_ADV', 'HRA-'.uniqid());
        $this->coordinator = User::factory()->create(['name' => 'Almocera, Divine']);
        $this->designate($this->coordinator, null, 'COORD', 'COORD-HRG8');

        $permission = Permission::firstOrCreate(['name' => 'homeroom-attendance.log'], ['module' => 'Homeroom Attendance', 'description' => 'log']);
        $role = Role::create(['name' => 'Role_'.uniqid()]);
        $role->permissions()->attach($permission->id);
        $this->adviser->roles()->attach($role->id);

        $this->report = MonthlyReport::create([
            'section_id' => $this->section->id, 'school_year_id' => $this->sy->id, 'month' => 10, 'year' => 2025,
            'status' => 'draft', 'school_days_count' => 20,
        ]);
    }

    private function designate(User $user, ?Section $section, string $categoryCode, string $code): void
    {
        $category = DesignationCategory::firstOrCreate(['code' => $categoryCode], ['name' => $categoryCode, 'is_active' => true]);
        $designation = Designation::create([
            'designation_category_id' => $category->id, 'section_id' => $section?->id,
            'code' => $code, 'name' => 'Homeroom', 'load_units' => 3, 'assignment_type' => 'admin', 'is_active' => true,
        ]);
        $facultyLoad = FacultyLoad::firstOrCreate(
            ['user_id' => $user->id, 'school_year_id' => $this->sy->id, 'academic_term_id' => $this->term->id],
        );
        LoadAssignment::create([
            'faculty_load_id' => $facultyLoad->id, 'user_id' => $user->id,
            'school_year_id' => $this->sy->id, 'academic_term_id' => $this->term->id,
            'assignment_type' => 'admin', 'section_id' => $section?->id, 'load_units' => 3,
            'description' => 'Homeroom', 'designation_id' => $designation->id,
        ]);
    }

    /** Prints the report and returns the [adviser, coordinator] users handed to the PDF renderer. */
    private function printed(?User $as = null): array
    {
        $captured = [];
        $this->mock(MonthlyReportPdfService::class, function ($mock) use (&$captured) {
            $mock->shouldReceive('render')->once()->andReturnUsing(function ($report, $section, $adviser, $coordinator) use (&$captured) {
                $captured = [$adviser, $coordinator];

                return new StreamedResponse(fn () => print('pdf'), 200);
            });
        });

        $this->actingAs($as ?? $this->adviser)->get(route('homeroom-attendance.monthly-report.print', $this->report))->assertOk();

        return $captured;
    }

    public function test_a_draft_names_the_assigned_adviser_and_coordinator(): void
    {
        [$adviser, $coordinator] = $this->printed();

        $this->assertSame($this->adviser->id, $adviser?->id);
        $this->assertSame($this->coordinator->id, $coordinator?->id);
    }

    public function test_a_submitted_report_names_the_submitter_and_still_the_assigned_coordinator(): void
    {
        $submitter = User::factory()->create();
        $this->report->update(['status' => 'submitted', 'submitted_by' => $submitter->id]);

        [$adviser, $coordinator] = $this->printed();

        $this->assertSame($submitter->id, $adviser?->id);
        $this->assertSame($this->coordinator->id, $coordinator?->id);
    }

    public function test_an_approved_report_keeps_the_actual_approver(): void
    {
        $approver = User::factory()->create();
        $this->report->update(['status' => 'approved', 'submitted_by' => $this->adviser->id, 'approved_by' => $approver->id]);

        [$adviser, $coordinator] = $this->printed();

        $this->assertSame($this->adviser->id, $adviser?->id);
        $this->assertSame($approver->id, $coordinator?->id);
    }

    public function test_a_section_with_no_assignments_still_prints_with_blank_names(): void
    {
        LoadAssignment::query()->delete();
        $admin = User::factory()->create();
        $role = Role::create(['name' => 'Role_'.uniqid()]);
        foreach (['homeroom-attendance.admin', 'homeroom-attendance.log'] as $name) {
            $role->permissions()->attach(Permission::firstOrCreate(['name' => $name], ['module' => 'Homeroom Attendance', 'description' => $name])->id);
        }
        $admin->roles()->attach($role->id);

        [$adviser, $coordinator] = $this->printed($admin);

        $this->assertNull($adviser);
        $this->assertNull($coordinator);
    }
}

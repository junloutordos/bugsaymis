<?php

namespace Tests\Feature\FacultyLoading;

use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\Designation;
use App\Models\FacultyLoading\DesignationCategory;
use App\Models\FacultyLoading\FacultyLoad;
use App\Models\FacultyLoading\LoadAssignment;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\FacultyLoading\Section;
use App\Models\User;
use App\Services\FacultyLoading\AdvisoryScheduleScopeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Covers directAdvisorySectionIds() — the "My Advisory" scope, which must be
 * strictly narrower than sectionIds(): a section-specific HR_ADV/HR_ACAD
 * designation only, never the grade-wide COORD-* widening that sectionIds()
 * folds in for oversight purposes.
 */
class AdvisoryScheduleScopeServiceTest extends TestCase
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

    private function assignDesignation(User $user, string $categoryCode, string $code, string $name, ?Section $section = null): LoadAssignment
    {
        $category = DesignationCategory::firstOrCreate(
            ['code' => $categoryCode],
            ['name' => $categoryCode, 'is_active' => true],
        );
        $designation = Designation::create([
            'designation_category_id' => $category->id, 'section_id' => $section?->id,
            'code' => $code, 'name' => $name, 'load_units' => 3,
            'assignment_type' => 'admin', 'is_active' => true,
        ]);
        $facultyLoad = FacultyLoad::create([
            'user_id' => $user->id, 'school_year_id' => $this->sy->id, 'academic_term_id' => $this->term->id,
        ]);

        return LoadAssignment::create([
            'faculty_load_id' => $facultyLoad->id, 'user_id' => $user->id,
            'school_year_id' => $this->sy->id, 'academic_term_id' => $this->term->id,
            'assignment_type' => 'admin', 'section_id' => $section?->id, 'load_units' => 3,
            'description' => $name, 'designation_id' => $designation->id,
        ]);
    }

    public function test_direct_advisory_section_ids_returns_the_advisers_own_section(): void
    {
        $section = $this->makeSection();
        $adviser = User::factory()->create();
        $this->assignDesignation($adviser, 'HR_ADV', 'HRA-G8-EMERALD', 'HR Adviser — G8 Emerald', $section);

        $ids = app(AdvisoryScheduleScopeService::class)->directAdvisorySectionIds($adviser, $this->term->id);

        $this->assertSame([$section->id], $ids);
    }

    public function test_direct_advisory_section_ids_excludes_grade_wide_coordinator_range(): void
    {
        $sectionA = $this->makeSection(['sectionname' => 'Diamond-'.uniqid()]);
        $sectionB = $this->makeSection(['sectionname' => 'Sapphire-'.uniqid()]);
        $coordinator = User::factory()->create();

        // Grade-wide coordinator: sectionIds() (full oversight scope) covers
        // both sections, but the coordinator has no section-specific
        // HR_ADV/HR_ACAD designation of their own.
        $this->assignDesignation($coordinator, 'COORD', 'COORD-HRG8', 'HR Coordinator (G8)');

        $fullScope = app(AdvisoryScheduleScopeService::class)->sectionIds($coordinator, $this->term->id);
        $directScope = app(AdvisoryScheduleScopeService::class)->directAdvisorySectionIds($coordinator, $this->term->id);

        $this->assertContains($sectionA->id, $fullScope);
        $this->assertContains($sectionB->id, $fullScope);
        $this->assertSame([], $directScope);
    }

    public function test_direct_advisory_section_ids_empty_for_user_with_no_designation(): void
    {
        $user = User::factory()->create();

        $ids = app(AdvisoryScheduleScopeService::class)->directAdvisorySectionIds($user, $this->term->id);

        $this->assertSame([], $ids);
    }
}

<?php

namespace Tests\Feature\IPCRV2\Rating;

use App\Models\Division;
use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\Designation;
use App\Models\FacultyLoading\DesignationCategory;
use App\Models\FacultyLoading\FacultyLoad;
use App\Models\FacultyLoading\LoadAssignment;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\Role;
use App\Models\User;

/** Small builders for the faculty-loading records the rating chain reads. */
trait RatingChainFixtures
{
    protected ?AcademicTerm $term = null;

    protected function term(): AcademicTerm
    {
        return $this->term ??= AcademicTerm::create([
            'school_year_id' => SchoolYear::create(['name' => '2026-2027', 'is_current' => true, 'start_date' => '2026-06-01', 'end_date' => '2027-03-31'])->id,
            'name' => 'Full Term', 'term_type' => 'full_term', 'is_current' => true,
        ]);
    }

    protected function designation(string $code, string $category): Designation
    {
        $cat = DesignationCategory::firstOrCreate(['name' => $category], ['code' => substr(md5($category), 0, 20)]);

        return Designation::firstOrCreate(['code' => $code], [
            'designation_category_id' => $cat->id, 'name' => $code, 'assignment_type' => 'admin', 'load_units' => 0,
        ]);
    }

    protected function person(string $name, array $attributes = []): User
    {
        return User::factory()->create(array_merge(['name' => $name, 'status' => 'active'], $attributes));
    }

    protected function withRole(User $user, string $role): User
    {
        $user->roles()->syncWithoutDetaching([Role::firstOrCreate(['name' => $role])->id]);

        return $user;
    }

    protected function load(User $user, array $attributes = []): LoadAssignment
    {
        $term = $this->term();
        $load = FacultyLoad::firstOrCreate(['user_id' => $user->id, 'academic_term_id' => $term->id], ['school_year_id' => $term->school_year_id]);

        return LoadAssignment::create(array_merge([
            'faculty_load_id' => $load->id, 'user_id' => $user->id, 'school_year_id' => $term->school_year_id,
            'academic_term_id' => $term->id, 'assignment_type' => 'admin', 'load_units' => 0,
        ], $attributes));
    }

    protected function holds(User $user, Designation $designation): LoadAssignment
    {
        return $this->load($user, ['designation_id' => $designation->id]);
    }

    protected function divisionChief(User $user, string $name = 'Curriculum and Instruction Division'): Division
    {
        return Division::factory()->create(['division_name' => $name, 'division_chief_id' => $user->id]);
    }

    protected function subject(string $name): \App\Models\FacultyLoading\Subject
    {
        return \App\Models\FacultyLoading\Subject::firstOrCreate(['code' => strtoupper(substr(md5($name), 0, 8))], ['name' => $name, 'grade_level' => 7, 'school_year_id' => $this->term()->school_year_id]);
    }

    protected function teaches(User $user, string $subject, float $units = 3): LoadAssignment
    {
        return $this->load($user, ['assignment_type' => 'teaching', 'subject_id' => $this->subject($subject)->id, 'load_units' => $units]);
    }

    protected function committee(string $name, array $attributes = []): \App\Models\FacultyLoading\Committee
    {
        return \App\Models\FacultyLoading\Committee::create(array_merge(['name' => $name], $attributes));
    }

    protected function seat(User $user, \App\Models\FacultyLoading\Committee $committee, string $role = 'member', array $attributes = []): \App\Models\FacultyLoading\FacultyCommitteeAssignment
    {
        return \App\Models\FacultyLoading\FacultyCommitteeAssignment::create(array_merge([
            'user_id' => $user->id, 'school_year_id' => $this->term()->school_year_id, 'academic_term_id' => $this->term()->id,
            'committee_id' => $committee->id, 'committee_name' => $committee->name, 'role' => $role, 'load_units' => 0, 'status' => 'active',
        ], $attributes));
    }

    protected function plan(string $successIndicator, array $attributes = []): \App\Models\WorkDistributionPlan
    {
        $outcome = \App\Models\AgencyOutcome::firstOrCreate(['outcome' => 'Outcome'], ['function_type' => 'Core Functions']);
        $indicator = \App\Models\PerformanceIndicator::firstOrCreate(['description' => 'Indicator'], ['agency_outcome_id' => $outcome->id]);

        return \App\Models\WorkDistributionPlan::create(array_merge(['performance_indicator_id' => $indicator->id, 'success_indicator' => $successIndicator], $attributes));
    }
}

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
        return Division::factory()->create(['name' => $name, 'division_chief_id' => $user->id]);
    }
}

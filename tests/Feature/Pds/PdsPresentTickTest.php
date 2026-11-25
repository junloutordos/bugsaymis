<?php

namespace Tests\Feature\Pds;

use App\Models\Pds;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PdsPresentTickTest extends TestCase
{
    use RefreshDatabase;

    private function save(array $override, ?Pds &$pds = null)
    {
        $user = User::factory()->create();
        $pds = Pds::create(['user_id' => $user->id]);
        $payload = array_merge($this->payload(), $override);

        return $this->actingAs($user)->from(route('pds.edit', $pds))->put(route('pds.update', $pds), $payload);
    }

    public function test_present_work_row_saves_without_to_date_and_round_trips(): void
    {
        $this->save(['work_experience' => [[
            'position' => 'Teacher III', 'agency' => 'PSHS-CRC', 'from_date' => '2020-06-01',
            'to_present' => true, 'monthly_salary' => '45000.50', 'salary_grade' => '17', 'salary_step' => '2',
        ]]], $pds)->assertSessionHasNoErrors();

        $this->assertDatabaseHas('pds_work_experience', [
            'pds_id' => $pds->id, 'to_present' => 1, 'to_date' => null,
            'monthly_salary' => '45000.50', 'salary_grade' => '17', 'salary_step' => '2',
        ]);
    }

    public function test_present_education_row_with_a_year_graduated_is_rejected(): void
    {
        $this->save(['education' => [[
            'level' => 'Graduate Studies', 'school_name' => 'MSU', 'from' => '2023', 'year_graduated' => '2025', 'to_present' => true,
        ]]])->assertSessionHasErrors('education.0.year_graduated');
    }

    public function test_present_row_with_a_to_date_is_rejected(): void
    {
        $this->save(['work_experience' => [[
            'position' => 'Teacher III', 'agency' => 'PSHS-CRC', 'to_date' => '2024-01-01', 'to_present' => true,
        ]]])->assertSessionHasErrors('work_experience.0.to_date');
    }

    public function test_two_present_rows_in_the_same_section_are_rejected(): void
    {
        $row = ['position' => 'A', 'agency' => 'B', 'to_present' => true];
        $this->save(['work_experience' => [$row, $row]])->assertSessionHasErrors('work_experience.1.to_present');
    }

    public function test_voluntary_and_education_present_round_trip(): void
    {
        $this->save([
            'voluntary_work' => [['organization' => 'Red Cross', 'from_date' => '2021-01-01', 'to_present' => true]],
            'education' => [['level' => 'Graduate Studies', 'school_name' => 'MSU', 'from' => '2023', 'to_present' => true]],
        ], $pds)->assertSessionHasNoErrors();

        $this->assertDatabaseHas('pds_voluntary_work', ['pds_id' => $pds->id, 'to_present' => 1, 'to_date' => null]);
        $this->assertDatabaseHas('pds_education', ['pds_id' => $pds->id, 'to_present' => 1]);
    }

    public function test_education_present_with_a_to_year_is_rejected(): void
    {
        $this->save(['education' => [['level' => 'College', 'school_name' => 'X', 'to' => '2024', 'to_present' => true]]])
            ->assertSessionHasErrors('education.0.to');
    }

    public function test_salary_grade_and_step_are_validated(): void
    {
        $this->save(['work_experience' => [['position' => 'A', 'agency' => 'B', 'salary_grade' => 'abc', 'salary_step' => '9', 'monthly_salary' => '-1']]])
            ->assertSessionHasErrors(['work_experience.0.salary_grade', 'work_experience.0.salary_step', 'work_experience.0.monthly_salary']);
    }

    public function test_legacy_payload_without_new_fields_still_saves(): void
    {
        $this->save(['work_experience' => [['position' => 'A', 'agency' => 'B', 'from_date' => '2019-01-01', 'to_date' => '2020-01-01']]], $pds)
            ->assertSessionHasNoErrors();
        $this->assertDatabaseHas('pds_work_experience', ['pds_id' => $pds->id, 'to_present' => 0]);
    }

    private function payload(): array
    {
        return [
            'personal_info' => ['surname' => 'Dela Cruz', 'first_name' => 'Juan', 'date_of_birth' => '1990-01-15', 'mobile_no' => '09171234567', 'citizenship_type' => 'Filipino'],
            'family_background' => [], 'children' => [], 'education' => [], 'eligibility' => [], 'work_experience' => [],
            'voluntary_work' => [], 'trainings' => [], 'skills_hobbies' => [], 'non_academic_recognition' => [],
            'membership_organizations' => [], 'questions' => [], 'references' => [], 'other_info' => [], 'work_experience_sheets' => [],
        ];
    }
}

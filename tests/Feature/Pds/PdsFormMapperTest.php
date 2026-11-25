<?php

namespace Tests\Feature\Pds;

use App\Models\Pds;
use App\Models\User;
use App\Services\Pds\PdsFormMapper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PdsFormMapperTest extends TestCase
{
    use RefreshDatabase;

    private function pds(array $info = []): Pds
    {
        $pds = Pds::create(['user_id' => User::factory()->create()->id]);
        $pds->personalInfo()->create(array_merge(['surname' => 'Dela Cruz', 'first_name' => 'Juan', 'date_of_birth' => '1990-02-01',
            'sex_at_birth' => 'Male', 'civil_status' => 'Single', 'citizenship_filipino' => 'Yes', 'citizenship_dual' => 'No'], $info));

        return $pds;
    }

    private function map(Pds $pds)
    {
        return app(PdsFormMapper::class)->map($pds);
    }

    public function test_maps_name_and_birth_date_to_the_2026_cells(): void
    {
        $c1 = $this->map($this->pds())->cells['C1'];
        $this->assertSame('Dela Cruz', $c1['D10']);
        $this->assertSame('01/02/1990', $c1['D13']);
    }

    public function test_civil_status_and_sex_tick_exactly_one_box_each(): void
    {
        $checks = $this->map($this->pds())->checks['C1'];
        $this->assertTrue($checks['D17']);
        foreach (['E17', 'D18', 'E19', 'D20', 'E16'] as $cell) {
            $this->assertFalse($checks[$cell], $cell);
        }
        $this->assertTrue($checks['D16']);
    }

    public function test_dual_citizenship_ticks_dual_and_the_birth_box_and_carries_the_country(): void
    {
        $form = $this->map($this->pds(['citizenship_filipino' => 'No', 'citizenship_dual' => 'Yes', 'citizenship_dual_type' => 'By Birth', 'citizenship_dual_country' => 'Japan']));
        $this->assertTrue($form->checks['C1']['K13']);
        $this->assertFalse($form->checks['C1']['J13']);
        $this->assertTrue($form->checks['C1']['L14']);
        $this->assertFalse($form->checks['C1']['M14']);
        $this->assertSame('Japan', $form->cells['C1']['J16']);
    }

    public function test_present_work_row_prints_PRESENT_and_salary_grade_step(): void
    {
        $pds = $this->pds();
        $pds->workExperience()->create(['position' => 'Teacher III', 'agency' => 'PSHS-CRC', 'from_date' => '2020-06-01',
            'to_present' => true, 'monthly_salary' => 45000.5, 'salary_grade' => '17', 'salary_step' => '2', 'government_service' => 'Yes']);
        $c2 = $this->map($pds)->cells['C2'];
        $this->assertSame('01/06/2020', $c2['A18']);
        $this->assertSame('PRESENT', $c2['C18']);
        $this->assertSame('45,000.50', $c2['J18']);
        $this->assertSame('17-2', $c2['K18']);
        $this->assertSame('Y', $c2['M18']);
    }

    public function test_zero_rows_produce_blank_tables_and_no_overflow_or_continuation_sheets(): void
    {
        $form = $this->map($this->pds());
        $this->assertSame([], array_filter($form->overflow));
        $this->assertSame(['C1', 'C2', 'C3', 'C4'], $form->usedSheets);
        $this->assertArrayNotHasKey('A18', $form->cells['C2'] ?? []);
    }

    public function test_overflow_rows_go_to_the_continuation_sheet_not_dropped(): void
    {
        $pds = $this->pds();
        for ($i = 1; $i <= 30; $i++) {
            $pds->workExperience()->create(['position' => "Job $i", 'agency' => 'X', 'from_date' => '2000-01-01']);
        }
        $form = $this->map($pds);
        $this->assertSame('Job 24', $form->cells['C2']['D41']);
        $this->assertSame('Job 25', $form->cells['C6_Work Exp cont.']['D7']);
        $this->assertSame('Job 30', $form->cells['C6_Work Exp cont.']['D12']);
        $this->assertContains('C6_Work Exp cont.', $form->usedSheets);
        $this->assertCount(6, $form->overflow['work']);
    }

    public function test_children_overflow_after_thirteen(): void
    {
        $pds = $this->pds();
        for ($i = 1; $i <= 15; $i++) {
            $pds->children()->create(['child_name' => "Child $i", 'child_date_of_birth' => '2010-01-01']);
        }
        $form = $this->map($pds);
        $this->assertSame('Child 13', $form->cells['C1']['I49']);
        $this->assertSame('Child 14', $form->cells['C7_Family Background cont. ']['I4']);
    }

    public function test_education_levels_fill_their_fixed_rows_and_extras_overflow(): void
    {
        $pds = $this->pds();
        $pds->education()->create(['level' => 'College', 'school_name' => 'MSU', 'degree' => 'BS Bio', 'from' => '2008', 'to' => '2012', 'year_graduated' => '2012']);
        $pds->education()->create(['level' => 'Graduate Studies', 'school_name' => 'UP', 'degree' => 'MS', 'from' => '2023', 'to_present' => true]);
        $pds->education()->create(['level' => 'College', 'school_name' => 'Second Degree U', 'degree' => 'BS 2']);
        $form = $this->map($pds);
        $this->assertSame('MSU', $form->cells['C1']['D58']);
        $this->assertSame('PRESENT', $form->cells['C1']['K59']);
        $this->assertSame('Second Degree U', $form->cells['C8_Educ. Background cont.']['D6']);
        $this->assertSame('College', $form->cells['C8_Educ. Background cont.']['A6']);
    }

    public function test_question_details_only_print_when_yes_and_no_is_ticked_otherwise(): void
    {
        $pds = $this->pds();
        $pds->questions()->create(['q34a_third_degree' => 1, 'q34a_details' => 'Cousin of Chief', 'q36_convicted' => 0, 'q36_details' => 'ignored']);
        $c4 = $this->map($pds)->cells['C4'];
        $checks = $this->map($pds)->checks['C4'];
        $this->assertTrue($checks['H3']);
        $this->assertFalse($checks['J3']);
        $this->assertSame('Cousin of Chief', $c4['H5']);
        $this->assertFalse($checks['H23']);
        $this->assertTrue($checks['J23']);
        $this->assertFalse($checks['H27']);
        $this->assertTrue($checks['J27'], 'an unanswered question is a NO on the form');
        $this->assertArrayNotHasKey('H24', $c4);
    }

    public function test_legacy_row_without_salary_prints_blank_salary(): void
    {
        $pds = $this->pds();
        $pds->workExperience()->create(['position' => 'Clerk', 'agency' => 'X', 'from_date' => '2001-01-01', 'to_date' => '2002-01-01']);
        $c2 = $this->map($pds)->cells['C2'];
        $this->assertSame('01/01/2002', $c2['C18']);
        $this->assertArrayNotHasKey('J18', $c2);
        $this->assertArrayNotHasKey('K18', $c2);
    }

    public function test_unsigned_form_has_no_signature_payload(): void
    {
        $this->assertNull($this->map($this->pds())->signature);
    }
}

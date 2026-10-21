<?php

namespace Tests\Feature\Payroll;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Payroll\PayrollMatchService;
use App\Services\Payroll\PayrollParserService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PayrollTemplateEmployeeNoTest extends TestCase
{
    use RefreshDatabase;

    private function person(string $name, ?string $empNo, ?string $category, string $status = 'active'): User
    {
        return User::factory()->create([
            'name' => $name, 'position' => '', 'employee_no' => $empNo, 'emp_category' => $category,
            'position' => 'Teacher I', 'status' => $status,
        ]);
    }

    private function cashier(): User
    {
        $user = User::factory()->create();
        $role = Role::create(['name' => 'Cashier_'.uniqid()]);
        $role->permissions()->attach(Permission::firstOrCreate(['name' => 'payroll.upload'], ['module' => 'Payroll', 'description' => 'Upload payroll'])->id);
        $user->roles()->attach($role->id);

        return $user;
    }

    public function test_template_lists_only_active_plantilla_employees_with_their_employee_no(): void
    {
        $this->person('Dela Cruz, Juan A.', 'DCJ-0123', 'Plantilla Teaching');
        $this->person('Reyes, Ana B.', 'RAB-0001', 'Plantilla Non-Teaching');
        $this->person('Cos, Pedro C.', 'CPC-0002', 'COS Teaching');
        $this->person('Gone, Gina G.', 'GGG-0003', 'Plantilla Teaching', 'inactive');

        $response = $this->actingAs($this->cashier())
            ->get(route('payroll.cashier.csv-template', ['type' => ['hazard_pay']]))
            ->assertOk();
        $csv = $response->getContent();

        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $rows = array_map('str_getcsv', array_filter(explode("\n", str_replace("\r\n", "\n", substr($csv, 3)))));
        $this->assertSame(['Name', 'Employee No.', 'Position', 'Hazard Pay', 'WHT Hazard Pay', 'Net Amount Due'], $rows[0]);
        $filled = collect(array_slice($rows, 1))->filter(fn ($r) => in_array($r[1], ['DCJ-0123', 'RAB-0001', 'CPC-0002', 'GGG-0003'], true))->pluck(1, 0);
        $this->assertSame(['Dela Cruz, Juan A.' => 'DCJ-0123', 'Reyes, Ana B.' => 'RAB-0001'], $filled->all());
        $this->assertSame('', $rows[1][3]);
    }

    public function test_the_downloaded_template_round_trips_through_the_parser_and_matcher(): void
    {
        $u = $this->person('Dela Cruz, Juan A.', 'DCJ-0123', 'Plantilla Teaching');
        $parser = app(PayrollParserService::class);
        $csv = $parser->csvTemplate('hazard_pay', [['name' => $u->name, 'employee_no' => $u->employee_no, 'position' => 'Teacher I']]);
        $filled = str_replace("Teacher I,,,", 'Teacher I,5000,250,4750', $csv);

        $items = $parser->parseMain('data:text/csv;base64,'.base64_encode($filled))['items'];
        $matched = app(PayrollMatchService::class)->matchItems($items);

        $this->assertCount(1, $matched);
        $this->assertSame('matched', $matched[0]['match_status']);
        $this->assertSame($u->id, $matched[0]['matched_user_id']);
    }

    public function test_employee_no_matching_ignores_case_and_stray_characters(): void
    {
        $u = $this->person('Dela Cruz, Juan A.', 'DCJ-0123', 'Plantilla Teaching');
        $items = [
            ['employee_name_raw' => 'DELA CRUZ, Juan A.', 'position' => '', 'employee_no' => "  dcj-0123 	"],
            ['employee_name_raw' => 'DELA CRUZ, Juan A.', 'position' => '', 'employee_no' => "'DCJ-0123"],
        ];

        foreach (app(PayrollMatchService::class)->matchItems($items) as $row) {
            $this->assertSame('matched', $row['match_status']);
            $this->assertSame($u->id, $row['matched_user_id']);
        }
    }

    public function test_an_id_that_belongs_to_a_different_person_is_sent_for_review(): void
    {
        $u = $this->person('Dela Cruz, Juan A.', 'DCJ-0123', 'Plantilla Teaching');
        $this->person('Reyes, Ana B.', 'RAB-0001', 'Plantilla Teaching');

        // Name says Reyes but the ID is Dela Cruz's — probably a mistyped ID.
        $row = app(PayrollMatchService::class)->matchItems([['employee_name_raw' => 'REYES, Ana B.', 'position' => '', 'employee_no' => 'DCJ-0123']])[0];

        $this->assertSame('probable', $row['match_status']);
        $this->assertSame($u->id, $row['matched_user_id']);
    }

    public function test_a_multi_word_last_name_does_not_raise_a_false_conflict(): void
    {
        $this->person('Dela Cruz, Juan A.', 'DCJ-0123', 'Plantilla Teaching');

        $row = app(PayrollMatchService::class)->matchItems([['employee_name_raw' => 'DELA CRUZ, Juan A.', 'position' => '', 'employee_no' => 'DCJ-0123']])[0];

        $this->assertSame('matched', $row['match_status']);
    }

    public function test_unknown_id_falls_back_to_name_matching(): void
    {
        $u = $this->person('Dela Cruz, Juan A.', 'DCJ-0123', 'Plantilla Teaching');

        $row = app(PayrollMatchService::class)->matchItems([['employee_name_raw' => 'DELA CRUZ, Juan A.', 'position' => '', 'employee_no' => 'NOPE-9']])[0];

        $this->assertSame($u->id, $row['matched_user_id']);
    }
}

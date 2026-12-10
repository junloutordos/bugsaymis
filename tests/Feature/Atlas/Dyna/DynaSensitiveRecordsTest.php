<?php

namespace Tests\Feature\Atlas\Dyna;

use App\Models\Consultation;
use App\Models\GuidanceConsultation;
use App\Models\Role;
use App\Models\User;
use App\Services\Atlas\Dyna\Tools\GetDisciplineCaseStatsTool;
use App\Services\Atlas\Dyna\Tools\GetModuleRecordsTool;
use App\Services\Atlas\Dyna\Tools\GetStudentFullProfileTool;
use App\Services\Atlas\Dyna\Tools\GetStudentInfoTool;
use App\Services\Atlas\Dyna\Tools\QueryDataTool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Health, guidance and discipline records must not reach the model (which runs
 * outside the Philippines) unless the setting is deliberately turned on.
 */
class DynaSensitiveRecordsTest extends TestCase
{
    use RefreshDatabase;

    private const SECRETS = ['SECRET-FEVER', 'SECRET-CONCERN', 'SECRET-OFFENSE'];

    private string $lastname;
    private int $studentId;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create();
        $this->admin->roles()->attach(Role::firstOrCreate(['name' => 'Administrator']));
        $this->admin = $this->admin->fresh();

        $this->lastname = 'Sensitive'.uniqid();
        $this->studentId = DB::table('students')->insertGetId(['lastname' => $this->lastname, 'firstname' => 'Test']);

        Consultation::create(['student_id' => $this->studentId, 'reason' => 'SECRET-FEVER', 'status' => 'completed']);
        GuidanceConsultation::create(['requestor_id' => $this->studentId, 'concern' => 'SECRET-CONCERN', 'status' => 'pending']);
        DB::table('discipline_cases')->insert([
            'case_no' => 'DC-1', 'student_id' => $this->studentId, 'filer_id' => $this->admin->id, 'status' => 'open', 'threat_level' => 'low',
            'nature_of_offense' => 'SECRET-OFFENSE', 'incident_date' => '2026-12-01', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function assertNoSecrets(array $result): void
    {
        $json = json_encode($result);
        foreach (self::SECRETS as $secret) {
            $this->assertStringNotContainsString($secret, $json);
        }
    }

    public function test_student_tools_withhold_the_records_and_say_where_to_look(): void
    {
        foreach ([
            [GetStudentFullProfileTool::class, ['identifier' => $this->lastname]],
            [GetStudentInfoTool::class, ['identifier' => $this->lastname]],
            [GetDisciplineCaseStatsTool::class, ['student_identifier' => $this->lastname]],
        ] as [$tool, $input]) {
            $result = app($tool)->execute($this->admin, $input);

            $this->assertNoSecrets($result);
            $this->assertStringContainsString('Open the', $result['withheld'] ?? '', $tool);
        }
    }

    public function test_discipline_totals_still_work(): void
    {
        $result = app(GetDisciplineCaseStatsTool::class)->execute($this->admin, []);

        $this->assertSame(1, (int) $result['byStatus']['open']);
    }

    public function test_module_lookup_gives_totals_without_rows(): void
    {
        $result = app(GetModuleRecordsTool::class)->execute($this->admin, ['module' => 'guidance']);

        $this->assertSame(1, $result['total']);
        $this->assertArrayNotHasKey('ui', $result);
        $this->assertNoSecrets($result);
    }

    public function test_data_query_allows_only_counts_on_those_tables(): void
    {
        $query = app(QueryDataTool::class);

        foreach (['consultations', 'guidance_consultations', 'discipline_cases', 'student_medical_history'] as $table) {
            $rows = $query->execute($this->admin, ['table' => $table]);
            $this->assertArrayHasKey('error', $rows, $table);
            $this->assertNoSecrets($rows);
        }

        $byText = $query->execute($this->admin, ['table' => 'consultations', 'aggregate' => ['fn' => 'count'], 'group_by' => ['reason']]);
        $probe = $query->execute($this->admin, ['table' => 'consultations', 'aggregate' => ['fn' => 'count'],
            'filters' => [['column' => 'student_id', 'op' => '=', 'value' => $this->studentId]]]);
        $this->assertArrayHasKey('error', $byText);
        $this->assertArrayHasKey('error', $probe);

        $totals = $query->execute($this->admin, ['table' => 'consultations', 'aggregate' => ['fn' => 'count'], 'group_by' => ['status']]);
        $this->assertArrayNotHasKey('error', $totals);
    }

    public function test_the_setting_turns_the_records_back_on(): void
    {
        config(['dyna.share_sensitive_student_records' => true]);

        $result = app(GetStudentFullProfileTool::class)->execute($this->admin, ['identifier' => $this->lastname]);

        $this->assertSame('SECRET-FEVER', $result['health_records'][0]['reason']);
        $this->assertArrayNotHasKey('withheld', $result);
    }
}

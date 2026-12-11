<?php

namespace Tests\Feature\ALP;

use App\Models\ALP\AlpCertificate;
use App\Models\ALP\AlpProgram;
use App\Models\ALP\AlpProgramCycle;
use App\Models\ALP\AlpSession;
use App\Models\User;
use App\Services\ALP\AlpConsolidatedReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\ALP\Concerns\MakesAlpSigners;
use Tests\TestCase;

/** SWR-2026-0075: the consolidated ALP reports. */
class AlpConsolidatedReportTest extends TestCase
{
    use MakesAlpSigners, RefreshDatabase;

    private AlpProgramCycle $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeClub('accredited');
        $program = AlpProgram::create(['code' => 'ALP-DEBATE', 'name' => 'Debate Society', 'status' => 'active']);
        $this->other = AlpProgramCycle::create(['alp_program_id' => $program->id, 'school_year_id' => $this->sy->id, 'status' => 'draft',
            'adviser_id' => $this->user([])->id, 'coordinator_id' => null]);
    }

    private function data(string $report, ?User $user = null): array
    {
        $response = $this->actingAs($user ?? $this->superUser())->get(route('alp.reports.consolidated.show', $report));
        $response->assertOk();

        return $response->viewData('page')['props']['report'];
    }

    private function superUser(): User
    {
        return $this->user(['alp.reports']);
    }

    public function test_every_report_renders_for_a_reports_user(): void
    {
        foreach (array_keys(AlpConsolidatedReportService::TITLES) as $key) {
            $this->assertCount(match ($key) { 'recognized' => 1, 'awards' => 0, default => 2 }, $this->data($key)['rows'], $key);
        }
    }

    public function test_an_adviser_sees_only_their_own_club(): void
    {
        $rows = $this->data('financials', $this->adviser)['rows'];

        $this->assertSame(['Chess Club'], array_column($rows, 'club'));
    }

    public function test_the_club_coordinator_sees_only_the_clubs_they_coordinate(): void
    {
        $this->assertSame(['Chess Club'], array_column($this->data('terminal', $this->coordinator)['rows'], 'club'));
    }

    public function test_a_user_without_any_alp_permission_is_refused(): void
    {
        $this->actingAs($this->user([]))->get(route('alp.reports.consolidated.show', 'financials'))->assertForbidden();
    }

    public function test_an_unknown_report_is_a_404(): void
    {
        $this->actingAs($this->superUser())->get(route('alp.reports.consolidated.show', 'nonsense'))->assertNotFound();
    }

    public function test_financials_add_up_per_club_and_in_total(): void
    {
        foreach ([['opening_balance', 1000], ['income', 500], ['expense', 200], ['turnover', 100]] as [$type, $amount]) {
            $this->cycle->financialEntries()->create(['transaction_date' => '2026-08-01', 'entry_type' => $type, 'description' => $type, 'amount' => $amount]);
        }
        $report = $this->data('financials');
        $chess = collect($report['rows'])->firstWhere('club', 'Chess Club');

        $this->assertEquals(1200, $chess['available']);
        $this->assertEquals(1200, $report['totals']['available']);
    }

    public function test_attendance_infractions_and_the_summary_rate(): void
    {
        $present = $this->member('Reyes');
        $absent = $this->member('Santos');
        $session = AlpSession::create(['alp_program_cycle_id' => $this->cycle->id, 'session_date' => '2026-08-10']);
        $session->attendance()->create(['alp_membership_id' => $present->id, 'status' => 'present']);
        $session->attendance()->create(['alp_membership_id' => $absent->id, 'status' => 'absent']);

        $infractions = collect($this->data('attendance')['rows'])->firstWhere('club', 'Chess Club');
        $summary = collect($this->data('summary')['rows'])->firstWhere('club', 'Chess Club');

        $this->assertSame(1, $infractions['members']);
        $this->assertSame(1, $infractions['absent']);
        $this->assertEquals(50.0, $summary['attendance_rate']);
    }

    public function test_certificates_split_issued_from_pending(): void
    {
        foreach (['approved', 'pending_cid'] as $i => $status) {
            AlpCertificate::create(['alp_program_cycle_id' => $this->cycle->id, 'alp_membership_id' => $this->member('C'.$i, 'completed')->id,
                'certificate_no' => 'T'.$i, 'status' => $status, 'data' => [], 'prepared_by' => $this->adviser->id]);
        }
        $row = collect($this->data('certificates')['rows'])->firstWhere('club', 'Chess Club');

        $this->assertSame([2, 1, 1], [$row['eligible'], $row['issued'], $row['pending']]);
    }

    public function test_recognized_lists_only_accredited_or_closed_clubs(): void
    {
        $this->assertSame(['Chess Club'], array_column($this->data('recognized')['rows'], 'club'));
    }

    public function test_pdf_and_excel_download_for_a_report_the_user_can_see(): void
    {
        $user = $this->superUser();
        $this->actingAs($user)->get(route('alp.reports.consolidated.pdf', 'terminal'))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->actingAs($user)->get(route('alp.reports.consolidated.xlsx', 'financials'))->assertOk();
    }
}

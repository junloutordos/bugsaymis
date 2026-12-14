<?php

namespace Tests\Feature\RequestCenter;

use App\Models\CsmResponse;
use App\Models\Permission;
use App\Models\RequestCenter\RecordRequest;
use App\Services\RequestCenter\ArtaReport;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SurveyAndDashboardTest extends TestCase
{
    use RefreshDatabase, MakesRequests;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('s3');
        Mail::fake();
    }

    private function answers(array $with = []): array
    {
        $sqd = array_fill_keys(array_map(fn ($i) => "sqd{$i}", range(0, 8)), 4);

        return $with + $sqd + ['client_type' => 'citizen', 'region_of_residence' => 'Caraga', 'cc1' => 1, 'cc2' => 1, 'cc3' => 1];
    }

    private function release(RecordRequest $request): void
    {
        $this->complete($request->fresh(), 'GMC', 'Guidance');
        $this->complete($request->fresh(), 'GMC', 'Guidance');
        $this->service()->release($request->fresh(), $this->staff('Records'), 'Maria', 'ID');
    }

    public function test_one_survey_per_released_request_without_an_account(): void
    {
        [$request, $token] = $this->fileRequest(['GMC']);
        $url = route('request-center.public.survey.store', $token);
        $this->post($url, $this->answers())->assertStatus(409);

        foreach ($request->attachments as $a) {
            $this->service()->verify($a, $this->staff('Guidance'));
        }
        $this->service()->receive($request, $this->staff('Guidance'));
        $this->release($request);

        $this->get(route('request-center.public.survey', $token))->assertOk();
        $this->post($url, $this->answers())->assertSessionHasNoErrors();
        $this->post($url, $this->answers(['sqd0' => 1]))->assertSessionHasNoErrors();

        $csm = CsmResponse::sole();
        $this->assertSame([RecordRequest::class, $request->id, null, 4, 'Guidance'], [$csm->respondable_type, $csm->respondable_id, $csm->user_id, $csm->sqd0, $csm->office_availed]);

        $admin = $this->staff('Administrator');
        $admin->roles()->first()->permissions()->syncWithoutDetaching(Permission::firstOrCreate(['name' => 'csm.view'], ['module' => 'csm', 'description' => 'x'])->id);
        $this->actingAs($admin)->get(route('csm.dashboard'))->assertOk()->assertSee('Record Request');
    }

    public function test_figures_leave_out_pauses_and_an_empty_month_has_no_percentage(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-14 09:00', 'Asia/Manila'));
        $request = $this->received(['GMC']);
        Carbon::setTestNow(Carbon::parse('2026-12-15 09:00', 'Asia/Manila'));
        $this->service()->returnToRequester($request, $this->staff('Guidance'), 'x');
        Carbon::setTestNow(Carbon::parse('2026-12-17 09:00', 'Asia/Manila'));
        $this->service()->resubmit($request->fresh(), []);
        $this->release($request);
        $this->post(route('request-center.public.survey.store', app(\App\Services\RequestCenter\RequestService::class)->trackingToken($request->fresh())), $this->answers(['cc1' => 4, 'sqd1' => 6]));

        $report = app(ArtaReport::class)->month(Carbon::parse('2026-12-01', 'Asia/Manila'));
        $this->assertSame([1, 1, 100.0], [$report['released'], $report['on_time'], $report['on_time_rate']]);
        $this->assertSame(1.0, $report['average_days']); // three working days, two of them returned
        $this->assertSame([1, 1], [$report['answered'], $report['released']]);
        $this->assertNull($report['dimensions']['Responsiveness']);
        $this->assertSame(0.0, $report['charter']['Know the Charter']);
        $this->assertSame(6, count($report['trend']));

        $empty = app(ArtaReport::class)->month(Carbon::parse('2026-01-01', 'Asia/Manila'));
        $this->assertSame([0, null, null, null], [$empty['released'], $empty['on_time_rate'], $empty['average_days'], $empty['satisfaction']]);
    }

    public function test_dashboard_is_for_report_holders_and_exports_the_month(): void
    {
        $request = $this->received(['GMC']);
        $this->release($request);

        $this->actingAs($this->staff('Cashier'))->get(route('request-center.dashboard.index'))->assertForbidden();
        $this->actingAs($this->staff('OCD'))->get(route('request-center.dashboard.index'))->assertOk()
            ->assertInertia(fn ($p) => $p->component('RequestCenter/Dashboard')->where('report.released', 1));
        $this->get(route('request-center.dashboard.export'))->assertOk()->assertDownload();
    }
}

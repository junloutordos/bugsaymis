<?php

namespace Tests\Feature\Digests\Blocks;

use App\Models\Division;
use App\Models\User;
use App\Services\Digest\Blocks\CampusSnapshotBlock;
use App\Services\Digest\RequestStats;
use App\Services\ExecutiveDashboardService;
use Mockery;

class CampusSnapshotBlockTest extends BlockTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $mock = Mockery::mock(ExecutiveDashboardService::class);
        $mock->shouldReceive('build')->with(null)->andReturn([
            'workforce' => ['headcount' => 155, 'leaveByStatus' => collect(['pending' => 4, 'approved' => 30])],
            'requests' => ['totalOpen' => 21, 'openOver7d' => 6],
        ]);
        $this->app->instance(ExecutiveDashboardService::class, $mock);
    }

    private function block(): CampusSnapshotBlock
    {
        return new CampusSnapshotBlock(app(ExecutiveDashboardService::class), new RequestStats());
    }

    public function test_null_for_regular_staff(): void
    {
        $this->assertNull($this->block()->build(User::factory()->create(), $this->period(), 'weekly'));
    }

    public function test_returns_kpis_for_division_chief(): void
    {
        $chief = User::factory()->create();
        Division::factory()->create(['division_chief_id' => $chief->id]);

        $data = $this->block()->build($chief, $this->period(), 'monthly');

        $this->assertSame(
            [['label' => 'Staff headcount', 'value' => '155'], ['label' => 'Open requests', 'value' => '21'],
             ['label' => 'Open over 7 days', 'value' => '6'], ['label' => 'Leave awaiting approval', 'value' => '4']],
            $data['kpis'],
        );
        $this->assertArrayNotHasKey('rollup', $data);
    }

    public function test_returns_kpis_for_ocd_and_administrator(): void
    {
        $this->assertNotNull($this->block()->build($this->userWithRole('OCD'), $this->period(), 'weekly'));
        $this->assertNotNull($this->block()->build($this->userWithRole('Administrator'), $this->period(), 'weekly'));
    }

    public function test_annual_adds_campus_filed_total_with_previous_period(): void
    {
        $dc = User::factory()->create()->id;
        \DB::table('it_job_requests')->insert(['user_id' => $dc, 'itjr_no' => 'ITJR-'.uniqid(), 'category' => 'Repair', 'title' => 'T', 'description' => 'D', 'divisionchief_id' => $dc, 'status' => 'Pending', 'created_at' => '2026-12-02 10:00:00', 'updated_at' => '2026-12-02 10:00:00']);

        $data = $this->block()->build($this->userWithRole('OCD'), $this->period(), 'annual');

        $this->assertSame(1, $data['rollup']['filed']);
        $this->assertSame(0, $data['rollup']['previous']);
    }
}

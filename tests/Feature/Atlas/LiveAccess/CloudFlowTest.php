<?php

namespace Tests\Feature\Atlas\LiveAccess;

use App\Models\Permission;
use App\Models\Role;
use App\Models\SystemSetting;
use App\Models\User;
use App\Services\Atlas\AtlasWatchTowerInfraService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Mockery\MockInterface;
use Tests\TestCase;

/** Server figures behind the Live Access "Cloud flow" view. */
class CloudFlowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->tab(true);
    }

    private function tab(bool $on): void
    {
        SystemSetting::updateOrCreate(['key' => 'watchtower.live_access'], ['value' => $on, 'group' => 'atlas']);
        SystemSetting::updateOrCreate(['key' => 'watchtower.command_center'], ['value' => true, 'group' => 'atlas']);
    }

    private function viewer(array $perms = ['atlas.watchtower.view']): User
    {
        $role = Role::create(['name' => 'Flow '.uniqid()]);
        foreach ($perms as $name) {
            $role->permissions()->attach(Permission::firstOrCreate(['name' => $name], ['module' => 'atlas'])->id);
        }
        $user = User::factory()->create(['email' => uniqid().'@crc.pshs.edu.ph']);
        $user->roles()->attach($role->id);

        return $user;
    }

    /** @param array<string, array<int, float>> $series seconds ago => value */
    private function metrics(?array $series): void
    {
        $points = $series === null ? null : collect($series)->map(fn (array $at) => collect($at)
            ->map(fn (float $value, int $ago) => ['timestamp' => now()->timestamp - $ago, 'value' => $value])
            ->sortBy('timestamp')->values()->all())->all();

        $this->mock(AtlasWatchTowerInfraService::class, fn (MockInterface $m) => $m->shouldReceive('liveMetrics')->andReturn($points));
    }

    private function flow(): array
    {
        return $this->actingAs($this->viewer())->getJson(route('atlas.watchtower.cloud-flow'))->assertOk()->json();
    }

    public function test_healthy_figures_come_from_the_latest_complete_minute(): void
    {
        $this->metrics([
            'requests' => [30 => 5, 90 => 240, 150 => 200],   // the 30 s old minute is still filling
            'latencyP99' => [90 => 0.42],
            'appCpu' => [90 => 21.5],
            'dbCpu' => [90 => 12],
            'dbConnections' => [90 => 18],
        ]);

        $flow = $this->flow();

        $this->assertTrue($flow['available']);
        $this->assertEquals(240, $flow['requestsPerMin']);
        $this->assertEquals(420, $flow['p99Ms']);
        $this->assertEquals(0, $flow['errors5xx']);
        $this->assertEquals(21.5, $flow['appCpu']);
        $this->assertSame(['balancer' => 'ok', 'app' => 'ok', 'database' => 'ok'], $flow['status']);
    }

    public function test_slow_or_busy_stages_warn_and_fail(): void
    {
        $this->metrics([
            'requests' => [90 => 100],
            'errors5xx' => [90 => 1, 1200 => 500],   // the old burst is over
            'latencyP99' => [90 => 2.5],
            'appCpu' => [90 => 92],
            'dbCpu' => [90 => 75],
        ]);
        $flow = $this->flow();
        $this->assertEquals(1, $flow['errors5xx']);
        $this->assertSame(['balancer' => 'danger', 'app' => 'danger', 'database' => 'warn'], $flow['status']);
    }

    public function test_figures_older_than_ten_minutes_are_unknown_not_healthy(): void
    {
        $this->metrics(['requests' => [900 => 100], 'appCpu' => [900 => 10]]);
        $flow = $this->flow();

        $this->assertNull($flow['requestsPerMin']);
        $this->assertNull($flow['errors5xx']);
        $this->assertSame(['balancer' => 'unknown', 'app' => 'unknown', 'database' => 'unknown'], $flow['status']);
    }

    public function test_an_aws_failure_says_unavailable(): void
    {
        $this->metrics(null);

        $this->assertFalse($this->flow()['available']);
    }

    public function test_needs_the_permission_and_the_live_access_switch(): void
    {
        $this->metrics(null);
        $this->actingAs($this->viewer(['atlas.watchtower.usage']))->getJson(route('atlas.watchtower.cloud-flow'))->assertForbidden();

        $this->tab(false);
        Cache::flush();
        $this->actingAs($this->viewer())->getJson(route('atlas.watchtower.cloud-flow'))->assertNotFound();
    }
}

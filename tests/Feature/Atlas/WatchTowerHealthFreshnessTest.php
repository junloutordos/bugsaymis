<?php

namespace Tests\Feature\Atlas;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * CloudWatch returns only the hours that had errors, so "the last data point" can be hours old. A 5xx reading from
 * three hours ago kept the whole page red ("Action needed / Degraded") until it left the 24-hour window.
 */
class WatchTowerHealthFreshnessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    private function command(array $errors5xxPoints, array $p99Points = []): \Illuminate\Testing\TestResponse
    {
        Cache::put('atlas.watchtower.infra', ['alb' => ['errors5xx' => $errors5xxPoints, 'latencyP99' => $p99Points]], 600);

        $role = Role::create(['name' => 'Watcher '.uniqid()]);
        $role->permissions()->attach(Permission::firstOrCreate(['name' => 'atlas.watchtower.view'], ['module' => 'Atlas', 'description' => 'v']));
        $u = User::factory()->create(['account_type' => 'employee', 'status' => 'active']);
        $u->roles()->attach($role);

        return $this->actingAs($u->fresh())->withSession(['mfa_verified_at' => now()->toIso8601String()])
            ->getJson(route('atlas.watchtower.command'))->assertOk();
    }

    public function test_a_5xx_reading_from_three_hours_ago_no_longer_turns_the_page_red(): void
    {
        $res = $this->command([['timestamp' => now()->subHours(3)->getTimestamp(), 'value' => 2]]);

        $res->assertJsonPath('health.errors5xx', 0);
        $this->assertNotSame('danger', $res->json('health.status'));
    }

    public function test_a_recent_5xx_reading_still_turns_it_red_and_is_counted(): void
    {
        $res = $this->command([
            ['timestamp' => now()->subHours(5)->getTimestamp(), 'value' => 9],
            ['timestamp' => now()->subMinutes(40)->getTimestamp(), 'value' => 2],
        ]);

        $res->assertJsonPath('health.status', 'danger')->assertJsonPath('health.errors5xx', 2);
    }

    public function test_no_5xx_data_at_all_is_not_red(): void
    {
        $res = $this->command([]);

        $res->assertJsonPath('health.errors5xx', 0)->assertJsonPath('health.status', 'ok');
    }
}

<?php

namespace Tests\Feature\Atlas;

use App\Models\Atlas\AtlasCostDaily;
use App\Models\Atlas\AtlasUsageHourly;
use App\Models\AuditLog;
use App\Models\Permission;
use App\Models\Role;
use App\Models\SystemSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class WatchTowerCommandCenterTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    private function viewer(array $perms = ['atlas.watchtower.view']): User
    {
        $role = Role::create(['name' => 'Watcher '.uniqid()]);
        foreach ($perms as $p) {
            $role->permissions()->attach(Permission::firstOrCreate(['name' => $p], ['module' => 'Atlas', 'description' => $p]));
        }
        $u = User::factory()->create(['account_type' => 'employee', 'status' => 'active']);
        $u->roles()->attach($role);

        return $u->fresh();
    }

    private function acting(User $u): self
    {
        return $this->actingAs($u)->withSession(['mfa_verified_at' => now()->toIso8601String()]);
    }

    public function test_non_view_user_is_forbidden_everywhere(): void
    {
        $u = $this->viewer(['atlas.watchtower.cost', 'atlas.watchtower.usage']);

        foreach (['command', 'cost', 'usage', 'cost.export', 'usage.export'] as $name) {
            $this->acting($u)->get(route('atlas.watchtower.'.$name))->assertForbidden();
        }
    }

    public function test_cost_endpoint_forbidden_without_cost_permission(): void
    {
        $this->acting($this->viewer())->get(route('atlas.watchtower.cost'))->assertForbidden();
        $this->acting($this->viewer())->get(route('atlas.watchtower.cost.export'))->assertForbidden();
    }

    public function test_usage_endpoint_forbidden_without_usage_permission(): void
    {
        $this->acting($this->viewer())->get(route('atlas.watchtower.usage'))->assertForbidden();
        $this->acting($this->viewer())->get(route('atlas.watchtower.usage.export'))->assertForbidden();
    }

    public function test_cost_endpoint_returns_expected_keys(): void
    {
        AtlasCostDaily::create(['usage_date' => now('UTC')->toDateString(), 'service' => 'Amazon S3', 'amount' => 2, 'fetched_at' => now()]);

        $this->acting($this->viewer(['atlas.watchtower.view', 'atlas.watchtower.cost']))
            ->getJson(route('atlas.watchtower.cost'))
            ->assertOk()
            ->assertJsonStructure(['summary' => ['hasData', 'monthToDate', 'forecast'], 'byService', 'trend', 'movers', 'anomalies', 'modules' => ['ready', 'rows', 'method']]);
    }

    public function test_usage_endpoint_returns_expected_keys(): void
    {
        AtlasUsageHourly::create(['hour_bucket' => now()->startOfHour(), 'module_key' => 'leave', 'user_id' => null, 'role_name' => 'Student', 'requests' => 4]);

        $this->acting($this->viewer(['atlas.watchtower.view', 'atlas.watchtower.usage']))
            ->getJson(route('atlas.watchtower.usage'))
            ->assertOk()
            ->assertJsonStructure(['hasData', 'topModules', 'topUsers', 'roleMix', 'heatmap' => ['cells', 'max', 'weekdays'], 'hourly', 'busiest']);
    }

    public function test_days_must_be_7_30_or_90(): void
    {
        $u = $this->viewer(['atlas.watchtower.view', 'atlas.watchtower.cost']);

        $this->acting($u)->getJson(route('atlas.watchtower.cost', ['days' => 14]))->assertStatus(422);
        $this->acting($u)->getJson(route('atlas.watchtower.cost', ['days' => 90]))->assertOk();
    }

    public function test_cost_and_usage_views_are_audited_once_per_hour(): void
    {
        $u = $this->viewer(['atlas.watchtower.view', 'atlas.watchtower.cost', 'atlas.watchtower.usage']);

        $this->acting($u)->getJson(route('atlas.watchtower.cost'));
        $this->acting($u)->getJson(route('atlas.watchtower.cost'));
        $this->acting($u)->getJson(route('atlas.watchtower.usage'));

        $this->assertSame(1, AuditLog::where('action', 'watchtower.cost.viewed')->count());
        $this->assertSame(1, AuditLog::where('action', 'watchtower.usage.viewed')->count());
    }

    public function test_command_endpoint_shape_and_spend_hidden_without_cost_permission(): void
    {
        $plain = $this->acting($this->viewer())->getJson(route('atlas.watchtower.command'))->assertOk();
        $plain->assertJsonStructure(['health' => ['status', 'failedJobs', 'exceptions', 'errors5xx', 'p99'], 'spend', 'attention']);
        $this->assertNull($plain->json('spend'));

        $withCost = $this->acting($this->viewer(['atlas.watchtower.view', 'atlas.watchtower.cost']))->getJson(route('atlas.watchtower.command'))->assertOk();
        $this->assertIsArray($withCost->json('spend'));
    }

    public function test_index_passes_flag_off_by_default_and_on_when_set(): void
    {
        $u = $this->viewer();
        $this->acting($u)->get(route('atlas.watchtower.index'))
            ->assertInertia(fn (Assert $page) => $page->where('commandCenter', false)->where('can.cost', false)->where('can.usage', false));

        SystemSetting::create(['key' => 'watchtower.command_center', 'value' => true, 'group' => 'watchtower']);
        $this->acting($u)->get(route('atlas.watchtower.index'))
            ->assertInertia(fn (Assert $page) => $page->where('commandCenter', true));
    }

    public function test_csv_exports_have_header_rows(): void
    {
        AtlasCostDaily::create(['usage_date' => now('UTC')->toDateString(), 'service' => 'Amazon S3', 'amount' => 2, 'fetched_at' => now()]);
        $u = $this->viewer(['atlas.watchtower.view', 'atlas.watchtower.cost', 'atlas.watchtower.usage']);

        $cost = $this->acting($u)->get(route('atlas.watchtower.cost.export'))->assertOk();
        $this->assertStringContainsString('Service,"Amount (USD)"', $cost->streamedContent());

        $usage = $this->acting($u)->get(route('atlas.watchtower.usage.export'))->assertOk();
        $this->assertStringContainsString('Module,Requests', $usage->streamedContent());
    }

    public function test_csv_exports_neutralise_spreadsheet_formulas_in_names(): void
    {
        $evil = User::factory()->create(['name' => '=HYPERLINK("http://x","click")']);
        AtlasUsageHourly::create(['hour_bucket' => now()->startOfHour(), 'module_key' => 'leave', 'user_id' => $evil->id, 'role_name' => 'Faculty', 'requests' => 4]);
        $u = $this->viewer(['atlas.watchtower.view', 'atlas.watchtower.usage']);

        $csv = $this->acting($u)->get(route('atlas.watchtower.usage.export'))->assertOk()->streamedContent();

        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringNotContainsString("\n=HYPERLINK", $csv);
        $this->assertStringNotContainsString('"=HYPERLINK', $csv);
    }
}

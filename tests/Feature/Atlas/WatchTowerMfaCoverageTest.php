<?php

namespace Tests\Feature\Atlas;

use App\Models\AuditLog;
use App\Models\Division;
use App\Models\MfaTrustedDevice;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Mfa\MfaPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class WatchTowerMfaCoverageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    private function viewer(array $extraPerms = []): User
    {
        $role = Role::create(['name' => 'Watcher '.uniqid()]);
        foreach (array_merge(['atlas.watchtower.view'], $extraPerms) as $p) {
            $role->permissions()->attach(Permission::firstOrCreate(['name' => $p], ['module' => 'Atlas', 'description' => $p]));
        }
        $u = User::factory()->create(['account_type' => 'employee', 'status' => 'active']);
        $u->roles()->attach($role);

        return $u->fresh();
    }

    private function emp(array $attrs = [], ?string $role = null): User
    {
        $u = User::factory()->create(array_merge(['account_type' => 'employee', 'status' => 'active'], $attrs));
        if ($role) {
            $u->roles()->attach(Role::firstOrCreate(['name' => $role]));
        }

        return $u->fresh();
    }

    private function enrolled(array $attrs = []): User
    {
        return $this->emp(array_merge(['two_factor_secret' => 'JBSWY3DPEHPK3PXP', 'two_factor_confirmed_at' => now()], $attrs));
    }

    private function acting(User $u): self
    {
        return $this->actingAs($u)->withSession(['mfa_verified_at' => now()->toIso8601String()]);
    }

    public function test_requires_the_watchtower_permission(): void
    {
        $this->actingAs($this->emp())->getJson(route('atlas.watchtower.mfa'))->assertForbidden();
    }

    public function test_summary_counts_only_active_employees(): void
    {
        $viewer = $this->viewer();
        $this->enrolled();
        $this->emp();
        $this->emp(['mfa_exempt_until' => now()->addDays(5)->toDateString()]);
        User::factory()->create(['account_type' => 'student', 'status' => 'active']);
        $this->emp(['status' => 'inactive']);
        $device = $this->enrolled();
        MfaTrustedDevice::create(['user_id' => $device->id, 'token_hash' => str_repeat('b', 64), 'expires_at' => now()->addDays(5)]);
        MfaTrustedDevice::create(['user_id' => $device->id, 'token_hash' => str_repeat('c', 64), 'expires_at' => now()->subDay()]);

        $s = $this->acting($viewer)->getJson(route('atlas.watchtower.mfa'))->assertOk()->json('summary');

        $this->assertSame(5, $s['employees']);       // viewer + enrolled + plain + exempt + device user
        $this->assertSame(2, $s['enrolled']);
        $this->assertSame(3, $s['notEnrolled']);
        $this->assertSame(1, $s['exempt']);
        $this->assertSame(1, $s['trustedDevices']);  // expired one not counted
        $this->assertSame(40.0, (float) $s['percent']);
        $this->assertSame('voluntary', $s['state']);
    }

    public function test_division_rows_add_up_and_least_covered_comes_first(): void
    {
        $viewer = $this->viewer();
        $a = Division::create(['division_name' => 'Alpha Division', 'status' => 'active']);
        $b = Division::create(['division_name' => 'Beta Division', 'status' => 'active']);
        $this->enrolled(['division_id' => $a->id]);
        $this->enrolled(['division_id' => $a->id]);
        $this->emp(['division_id' => $b->id]);
        $this->emp(['division_id' => $b->id]);

        $s = $this->acting($viewer)->getJson(route('atlas.watchtower.mfa'))->json('summary');
        $div = collect($s['divisions']);

        $this->assertSame($s['employees'], $div->sum(fn ($d) => $d['enrolled'] + $d['not_enrolled'] + $d['exempt']));
        $names = $div->pluck('name')->values();
        $this->assertLessThan($names->search('Alpha Division'), $names->search('Beta Division'));
    }

    public function test_not_enrolled_list_has_the_columns_the_table_needs(): void
    {
        $viewer = $this->viewer();
        $d = Division::create(['division_name' => 'Gamma Division', 'status' => 'active']);
        $target = $this->emp(['name' => 'Rowena Cruz', 'division_id' => $d->id, 'mfa_last_reminded_at' => now()->subDay()], 'Faculty');
        AuditLog::create(['user_id' => $target->id, 'action' => 'login', 'auditable_type' => User::class, 'auditable_id' => $target->id]);
        $this->enrolled(['name' => 'Already Enrolled']);

        $rows = collect($this->acting($viewer)->getJson(route('atlas.watchtower.mfa'))->json('rows'));
        $row = $rows->firstWhere('name', 'Rowena Cruz');

        $this->assertNotNull($row);
        $this->assertNull($rows->firstWhere('name', 'Already Enrolled'));
        $this->assertSame('Gamma Division', $row['division']);
        $this->assertSame('Faculty', $row['role']);
        $this->assertSame('not_started', $row['status']);
        $this->assertNotNull($row['last_login_at']);
        $this->assertNotNull($row['last_reminded_at']);
        $this->assertTrue($row['can_exempt']);
    }

    public function test_exempt_users_are_flagged_with_their_date_and_guarded_roles_cannot_be_exempted(): void
    {
        $viewer = $this->viewer();
        $this->emp(['name' => 'Exempt Person', 'mfa_exempt_until' => now()->addDays(9)->toDateString()]);
        $this->emp(['name' => 'Payroll Person'], 'Payroll Officer');

        $rows = collect($this->acting($viewer)->getJson(route('atlas.watchtower.mfa'))->json('rows'));

        $this->assertSame('exempt', $rows->firstWhere('name', 'Exempt Person')['status']);
        $this->assertSame(now()->addDays(9)->toDateString(), $rows->firstWhere('name', 'Exempt Person')['exempt_until']);
        $this->assertFalse($rows->firstWhere('name', 'Payroll Person')['can_exempt']);
    }

    public function test_filters_by_search_division_and_role(): void
    {
        $viewer = $this->viewer();
        $d = Division::create(['division_name' => 'Delta Division', 'status' => 'active']);
        $this->emp(['name' => 'Zelda Match', 'division_id' => $d->id], 'Faculty');
        $this->emp(['name' => 'Other Person'], 'Staff');

        $by = fn (array $q) => collect($this->acting($viewer)->getJson(route('atlas.watchtower.mfa', $q))->json('rows'))->pluck('name')->all();

        $this->assertSame(['Zelda Match'], $by(['search' => 'zelda']));
        $this->assertSame(['Zelda Match'], $by(['division_id' => $d->id]));
        $this->assertSame(['Other Person'], $by(['role' => 'Staff']));
    }

    public function test_payload_never_contains_secret_material_and_reports_permissions(): void
    {
        $viewer = $this->viewer(['mfa.policy.manage']);
        $this->enrolled();

        $json = $this->acting($viewer)->getJson(route('atlas.watchtower.mfa'))->assertOk()->getContent();

        $this->assertStringNotContainsString('two_factor', $json);
        $this->assertStringNotContainsString('token_hash', $json);
        $this->assertTrue(json_decode($json, true)['canManage']);
        $this->assertFalse(json_decode($json, true)['canReset']);
    }

    public function test_recent_activity_lists_mfa_events_in_plain_language(): void
    {
        $viewer = $this->viewer();
        $actor = $this->emp(['name' => 'Ana Reyes']);
        AuditLog::create(['user_id' => $actor->id, 'action' => 'mfa.enrolled', 'auditable_type' => User::class, 'auditable_id' => $actor->id]);
        AuditLog::create(['user_id' => $actor->id, 'action' => 'dts.something', 'auditable_type' => User::class, 'auditable_id' => $actor->id]);

        $activity = collect($this->acting($viewer)->getJson(route('atlas.watchtower.mfa'))->json('activity'));

        $this->assertCount(1, $activity);
        $this->assertSame('Ana Reyes', $activity[0]['actor']);
        $this->assertStringContainsString('multi-factor', strtolower($activity[0]['what']));
    }

    public function test_csv_export_has_a_header_and_one_row_per_person(): void
    {
        $viewer = $this->viewer();
        $this->emp(['name' => 'Csv One']);
        $this->emp(['name' => 'Csv Two']);

        $response = $this->acting($viewer)->get(route('atlas.watchtower.mfa', ['export' => 'csv']))->assertOk();
        $lines = array_values(array_filter(explode("\n", trim($response->streamedContent()))));

        $this->assertStringContainsString('Name', $lines[0]);
        $this->assertCount(4, $lines); // header + viewer + two people (viewer is un-enrolled too)
        $this->assertStringContainsString('Csv One', implode("\n", $lines));
    }

    public function test_status_filter_splits_set_up_exempt_and_not_started_people(): void
    {
        $viewer = $this->viewer();
        $on = $this->enrolled(['name' => 'Done Dora']);
        $ex = $this->emp(['name' => 'Exempt Eve', 'mfa_exempt_until' => now()->addDays(10)]);
        $off = $this->emp(['name' => 'Todo Tom']);

        $names = fn (string $status) => collect($this->acting($viewer)->getJson(route('atlas.watchtower.mfa', ['status' => $status]))->assertOk()->json('rows'))->pluck('name')->all();

        $this->assertSame(['Done Dora'], array_values(array_intersect($names('enrolled'), ['Done Dora', 'Exempt Eve', 'Todo Tom'])));
        $this->assertSame(['Exempt Eve'], $names('exempt'));
        $notEnrolled = $names('not_enrolled');
        $this->assertContains('Todo Tom', $notEnrolled);
        $this->assertContains('Exempt Eve', $notEnrolled);
        $this->assertNotContains('Done Dora', $notEnrolled);
        $this->assertEqualsCanonicalizing(
            array_merge($names('enrolled'), $notEnrolled),
            $names('all')
        );
        $this->assertContains('Todo Tom', $names('missing-status')); // unknown value falls back to the default
    }

    public function test_set_up_rows_carry_the_date_and_cannot_be_exempted(): void
    {
        $viewer = $this->viewer();
        $this->enrolled(['name' => 'Done Dora']);

        $row = collect($this->acting($viewer)->getJson(route('atlas.watchtower.mfa', ['status' => 'enrolled']))->json('rows'))->firstWhere('name', 'Done Dora');

        $this->assertSame('enrolled', $row['status']);
        $this->assertNotNull($row['enrolled_at']);
        $this->assertFalse($row['can_exempt']);
        $this->assertFalse($row['has_passkey']);
    }

    public function test_status_filter_combines_with_division_and_the_csv_follows_it(): void
    {
        $viewer = $this->viewer();
        $d = Division::factory()->create();
        $this->enrolled(['name' => 'Csv Done', 'division_id' => $d->id]);
        $this->enrolled(['name' => 'Csv Elsewhere']);
        $this->emp(['name' => 'Csv Todo', 'division_id' => $d->id]);

        $rows = $this->acting($viewer)->getJson(route('atlas.watchtower.mfa', ['status' => 'enrolled', 'division_id' => $d->id]))->json('rows');
        $this->assertSame(['Csv Done'], collect($rows)->pluck('name')->all());

        $csv = $this->acting($viewer)->get(route('atlas.watchtower.mfa', ['export' => 'csv', 'status' => 'enrolled']))->streamedContent();
        $this->assertStringContainsString('Csv Done', $csv);
        $this->assertStringNotContainsString('Csv Todo', $csv);
        $this->assertStringContainsString('Set up on', $csv);
    }

    public function test_the_list_is_cheap_on_a_second_call(): void
    {
        $viewer = $this->viewer();
        $this->emp(['name' => 'Cache Carl']);
        $this->acting($viewer)->getJson(route('atlas.watchtower.mfa'))->assertOk();

        \DB::enableQueryLog();
        $this->acting($viewer)->getJson(route('atlas.watchtower.mfa'))->assertOk();
        $loginQueries = collect(\DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'MAX(created_at)'))->count();

        $this->assertSame(0, $loginQueries);
    }

    public function test_overview_page_carries_the_coverage_summary_for_its_card(): void
    {
        $viewer = $this->viewer();
        $this->enrolled();
        app(MfaPolicy::class)->setEnforceAt(now()->addDays(7), $viewer);

        $this->acting($viewer)->get(route('atlas.watchtower.index'))
            ->assertInertia(fn (Assert $p) => $p
                ->component('Atlas/WatchTower')
                ->where('mfa.employees', 2)
                ->where('mfa.enrolled', 1)
                ->where('mfa.state', 'announced')
                ->where('mfa.daysUntilEnforcement', 7)
                ->missing('mfa.divisions'));
    }
}

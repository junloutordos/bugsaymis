<?php

namespace Tests\Feature\Atlas\LiveAccess;

use App\Models\Atlas\AtlasPresenceHourly;
use App\Models\Permission;
use App\Models\Role;
use App\Models\SystemSetting;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class LiveAccessHistoryEndpointTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Carbon::setTestNow('2026-12-15 10:20:00');
        SystemSetting::updateOrCreate(['key' => 'watchtower.live_access'], ['value' => true, 'group' => 'atlas']);
        SystemSetting::updateOrCreate(['key' => 'watchtower.command_center'], ['value' => true, 'group' => 'atlas']);
    }

    private function row(string $hour, array $over = []): void
    {
        AtlasPresenceHourly::create($over + [
            'hour_bucket' => $hour, 'place_key' => 'campus', 'place_label' => 'Campus', 'lat' => 8.9, 'lon' => 125.6, 'campus' => true,
            'audience' => 'staff', 'device' => 'all', 'os' => 'all', 'peak_sessions' => 1, 'peak_people' => 1,
        ]);
    }

    private function city(string $key, string $label): array
    {
        return ['place_key' => $key, 'place_label' => $label, 'campus' => false, 'lat' => 9.8, 'lon' => 125.5];
    }

    private function fetch(string $range = '24h', array $perms = ['atlas.watchtower.view']): TestResponse
    {
        $role = Role::create(['name' => 'Watcher '.uniqid()]);
        foreach ($perms as $p) {
            $role->permissions()->attach(Permission::firstOrCreate(['name' => $p], ['module' => 'Atlas', 'description' => $p]));
        }
        $u = User::factory()->create(['account_type' => 'employee', 'status' => 'active']);
        $u->roles()->attach($role);

        return $this->actingAs($u->fresh())
            ->withSession(['mfa_verified_at' => now()->toIso8601String()])
            ->getJson(route('atlas.watchtower.live-access.history', ['range' => $range]));
    }

    public function test_requires_view_permission(): void
    {
        $this->fetch('24h', ['atlas.watchtower.usage'])->assertForbidden();
    }

    public function test_range_must_be_24h_or_7d(): void
    {
        $this->fetch('30d')->assertStatus(422);
    }

    public function test_small_student_and_parent_groups_are_merged_in_history_too(): void
    {
        $this->row('2026-12-15 09:00:00', ['audience' => 'student', 'peak_people' => 4] + $this->city('ph:caraga:bislig', 'Bislig, Caraga'));
        $this->row('2026-12-15 09:00:00', ['audience' => 'student', 'peak_people' => 7] + $this->city('ph:caraga:tandag', 'Tandag, Caraga'));

        $response = $this->fetch()->assertOk();

        $this->assertStringNotContainsString('Bislig', $response->getContent());
        $this->assertSame(['students' => 4, 'parents' => 0], $response->json('hours.0.other'));
        $this->assertSame(7, $response->json('hours.0.places.0.students'));
        $this->assertSame(['label' => 'Tandag, Caraga', 'people' => 7], $response->json('insights.top_place'));
    }

    public function test_hours_are_ordered_and_labelled_in_app_timezone(): void
    {
        $this->row('2026-12-15 09:00:00', ['peak_people' => 12]);
        $this->row('2026-12-15 08:00:00', ['peak_people' => 3]);
        $this->row('2026-12-13 08:00:00', ['peak_people' => 99]); // outside 24h
        $this->row('2026-12-15 09:00:00', ['device' => 'phone', 'os' => 'Android', 'peak_people' => 50]); // breakdown rows are not people

        $json = $this->fetch()->assertOk()->json();

        $this->assertSame(
            [Carbon::parse('2026-12-15 08:00:00')->toIso8601String(), Carbon::parse('2026-12-15 09:00:00')->toIso8601String()],
            array_column($json['hours'], 'at'),
        );
        $this->assertSame(12, $json['insights']['peak_hour']['people']);
        $this->assertSame([3, 12], array_column($json['hours'], 'people'));
        $this->assertNull($json['insights']['top_place']); // campus is not a "top place"
        $this->assertCount(3, $this->fetch('7d')->json('hours'));
    }

    public function test_empty_history_returns_no_insights(): void
    {
        $json = $this->fetch()->assertOk()->json();

        $this->assertSame([], $json['hours']);
        $this->assertSame(['peak_hour' => null, 'top_place' => null], $json['insights']);
    }
}

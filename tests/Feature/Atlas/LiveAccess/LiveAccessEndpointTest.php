<?php

namespace Tests\Feature\Atlas\LiveAccess;

use App\Models\HR\OnlinePunchGeofenceZone;
use App\Models\AuditLog;
use App\Models\Permission;
use App\Models\Role;
use App\Models\SystemSetting;
use App\Models\User;
use App\Services\Atlas\LiveAccess\PresenceStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class LiveAccessEndpointTest extends TestCase
{
    use RefreshDatabase;

    private int $member = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->tab(true);
    }

    private function tab(bool $on): void
    {
        SystemSetting::updateOrCreate(['key' => 'watchtower.live_access'], ['value' => $on, 'group' => 'atlas']);
    }

    private function viewer(array $perms = ['atlas.watchtower.view', 'atlas.watchtower.usage']): User
    {
        $role = Role::create(['name' => 'Watcher '.uniqid()]);
        foreach ($perms as $p) {
            $role->permissions()->attach(Permission::firstOrCreate(['name' => $p], ['module' => 'Atlas', 'description' => $p]));
        }
        $u = User::factory()->create(['account_type' => 'employee', 'status' => 'active']);
        $u->roles()->attach($role);

        return $u->fresh();
    }

    private function staff(string $name = 'Juana Dela Cruz', array $attrs = []): User
    {
        $u = User::factory()->create(['name' => $name, 'account_type' => 'employee', 'status' => 'active']);
        $u->forceFill($attrs)->save();

        return $u;
    }

    private function seen(string $subject, array $over = []): void
    {
        app(PresenceStore::class)->put('m'.(++$this->member), $over + [
            'subject' => $subject,
            'user_id' => str_starts_with($subject, 'u:') ? (int) substr($subject, 2) : null,
            'audience' => 'staff', 'device' => 'desktop', 'os' => 'Windows', 'browser' => 'Chrome',
            'place_key' => 'campus', 'place_label' => 'Campus', 'country' => 'PH', 'lat' => 8.9, 'lon' => 125.6, 'campus' => true,
            'module_key' => 'leave', 'module_name' => 'Leave Applications', 'app' => 'web', 'at' => now()->timestamp,
        ]);
    }

    private function city(string $key = 'ph:caraga:surigao', string $label = 'Surigao, Caraga'): array
    {
        return ['place_key' => $key, 'place_label' => $label, 'campus' => false, 'lat' => 9.8, 'lon' => 125.5];
    }

    private function fetch(?User $viewer = null): TestResponse
    {
        Cache::flush();

        return $this->actingAs($viewer ?? $this->viewer())
            ->withSession(['mfa_verified_at' => now()->toIso8601String()])
            ->getJson(route('atlas.watchtower.live-access'));
    }

    private function place(array $json, string $key): ?array
    {
        return collect($json['places'])->firstWhere('key', $key);
    }

    public function test_the_campus_marker_uses_the_nearby_geofence_zone(): void
    {
        OnlinePunchGeofenceZone::query()->delete();
        $this->seen('u:'.$this->staff()->id);
        $zone = fn (float $lat, float $lon, bool $active = true) => OnlinePunchGeofenceZone::create([
            'label' => 'Zone', 'latitude' => $lat, 'longitude' => $lon, 'radius_meters' => 300, 'is_active' => $active,
        ]);
        $zone(14.5995, 120.9842);          // far away: not the campus
        $zone(8.9500, 125.6000, false);    // switched off
        $zone(8.9761200, 125.5992400);

        $this->assertSame(['lat' => 8.97612, 'lon' => 125.59924], $this->fetch()->json('campus'));
    }

    public function test_without_a_zone_the_campus_marker_uses_the_configured_point(): void
    {
        OnlinePunchGeofenceZone::query()->delete();
        $this->seen('u:'.$this->staff()->id);

        $this->assertSame(['lat' => 8.9, 'lon' => 125.6], $this->fetch()->json('campus'));
    }

    public function test_requires_view_permission(): void
    {
        $this->fetch($this->viewer(['atlas.watchtower.usage']))->assertForbidden();
    }

    public function test_is_404_while_the_tab_is_off(): void
    {
        $this->tab(false);

        $this->fetch()->assertNotFound();
    }

    public function test_shows_people_at_their_place_with_counts(): void
    {
        $a = $this->staff('Juana Dela Cruz', ['profile_picture' => 'profile_pictures/1.jpg']);
        $this->seen('u:'.$a->id);
        $this->seen('u:'.$this->staff('Pedro Santos')->id, $this->city());

        $json = $this->fetch()->assertOk()->json();

        $this->assertTrue($json['available']);
        $this->assertSame(['online' => 2, 'campus' => 1, 'elsewhere' => 1, 'devices' => 2, 'places' => 2], $json['counts']);
        $campus = $this->place($json, 'campus');
        $this->assertSame(1, $campus['staff']);
        $this->assertFalse($campus['approximate']);
        $this->assertSame('Juana Dela Cruz', $campus['people'][0]['name']);
        $this->assertSame('JC', $campus['people'][0]['initials']);
        $this->assertSame('profile_pictures/1.jpg', $campus['people'][0]['photo']);
        $this->assertSame('active', $campus['people'][0]['state']);
        $this->assertTrue($this->place($json, 'ph:caraga:surigao')['approximate']);
        $this->assertCount(2, $json['feed']);
        $this->assertSame(['desktop' => 2], $json['breakdown']['devices']);
        $this->assertSame(['Leave Applications' => 2], $json['breakdown']['modules']);
    }

    public function test_without_usage_permission_no_names_ids_or_photos_are_sent(): void
    {
        $user = $this->staff('Secret Name', ['profile_picture' => 'profile_pictures/secret.jpg']);
        $this->seen('u:'.$user->id);

        $response = $this->fetch($this->viewer(['atlas.watchtower.view']))->assertOk();

        $this->assertStringNotContainsString('Secret', $response->getContent());
        $this->assertStringNotContainsString('secret.jpg', $response->getContent());
        $this->assertStringNotContainsString('u:'.$user->id, $response->getContent());
        $this->assertSame([], $response->json('places.0.people'));
        $this->assertSame([], $response->json('feed'));
        $this->assertSame(1, $response->json('places.0.staff'));
    }

    public function test_students_and_parents_are_never_listed_individually(): void
    {
        foreach (range(1, 6) as $i) {
            $this->seen("s:13-2026-00{$i}", ['audience' => 'student']);
        }
        $this->seen('p:9', ['audience' => 'parent']);

        $response = $this->fetch()->assertOk();

        $this->assertStringNotContainsString('13-2026', $response->getContent());
        $this->assertSame([], $response->json('places.0.people'));
        $this->assertSame([], $response->json('feed'));
        $this->assertSame(6, $response->json('places.0.students'));
        $this->assertSame(1, $response->json('places.0.parents'));
    }

    public function test_fewer_than_5_students_and_parents_at_a_place_are_merged_into_other(): void
    {
        foreach (range(1, 4) as $i) {
            $this->seen("s:a{$i}", ['audience' => 'student'] + $this->city('ph:caraga:bislig', 'Bislig, Caraga'));
        }
        foreach (range(1, 5) as $i) {
            $this->seen("s:b{$i}", ['audience' => 'student'] + $this->city('ph:caraga:tandag', 'Tandag, Caraga'));
        }

        $response = $this->fetch()->assertOk();

        $this->assertStringNotContainsString('Bislig', $response->getContent());
        $this->assertSame(['students' => 4, 'parents' => 0], $response->json('other'));
        $this->assertSame(5, $this->place($response->json(), 'ph:caraga:tandag')['students']);
        $this->assertSame(9, $response->json('counts.online'));
    }

    public function test_two_devices_give_one_person_with_two_devices_and_counted_once(): void
    {
        $id = $this->staff()->id;
        $this->seen('u:'.$id);
        $this->seen('u:'.$id, ['device' => 'phone', 'os' => 'Android']);

        $json = $this->fetch()->json();

        $this->assertSame(1, $json['counts']['online']);
        $this->assertSame(2, $json['counts']['devices']);
        $this->assertCount(1, $json['places'][0]['people']);
        $this->assertCount(2, $json['places'][0]['people'][0]['devices']);
    }

    public function test_same_device_under_two_session_ids_shows_once(): void
    {
        $id = $this->staff()->id;
        $this->seen('u:'.$id, ['module_name' => 'Old', 'at' => now()->subMinutes(2)->timestamp]);
        $this->seen('u:'.$id, ['module_name' => 'New']);

        $json = $this->fetch()->json();

        $this->assertSame(1, $json['counts']['devices']);
        $this->assertSame('New', $json['places'][0]['people'][0]['devices'][0]['module']);
        $this->assertSame(['desktop' => 1], $json['breakdown']['devices']);
    }

    public function test_inactive_and_suspended_accounts_are_left_out(): void
    {
        $this->seen('u:'.$this->staff('Gone', ['status' => 'inactive'])->id);
        $this->seen('u:'.$this->staff('Held', ['suspended_at' => now()])->id);
        $this->seen('u:999999');

        $json = $this->fetch()->json();

        $this->assertSame(0, $json['counts']['online']);
        $this->assertSame([], $json['places']);
    }

    public function test_state_turns_idle_after_5_minutes_and_is_dropped_after_30(): void
    {
        $this->seen('u:'.$this->staff('Idle Person')->id, ['at' => now()->subMinutes(10)->timestamp]);
        $this->seen('u:'.$this->staff('Gone Person')->id, ['at' => now()->subMinutes(31)->timestamp]);

        $json = $this->fetch()->json();

        $this->assertSame(0, $json['counts']['online']);
        $this->assertCount(1, $json['places'][0]['people']);
        $this->assertSame('idle', $json['places'][0]['people'][0]['state']);
    }

    public function test_outside_ph_and_unknown_places_are_listed_not_plotted(): void
    {
        $this->seen('u:'.$this->staff('Abroad One')->id, ['place_key' => 'intl:SG', 'place_label' => 'SG', 'country' => 'SG', 'campus' => false, 'lat' => null, 'lon' => null]);
        $this->seen('u:'.$this->staff('Nowhere Two')->id, ['place_key' => 'unknown', 'place_label' => 'Location unavailable', 'country' => null, 'campus' => false, 'lat' => null, 'lon' => null]);

        $json = $this->fetch()->json();

        $this->assertSame([], $json['places']);
        $this->assertSame([['country' => 'SG', 'count' => 1]], $json['outside_ph']);
        $this->assertSame(1, $json['unknown']);
        $this->assertSame(2, $json['counts']['elsewhere']);
    }

    public function test_small_groups_abroad_are_counted_in_other_places(): void
    {
        $abroad = ['audience' => 'student', 'place_key' => 'intl:SG', 'place_label' => 'SG', 'country' => 'SG', 'campus' => false, 'lat' => null, 'lon' => null];
        $this->seen('s:a', $abroad);
        $this->seen('s:b', $abroad);

        $json = $this->fetch()->json();

        $this->assertSame([], $json['outside_ph']);
        $this->assertSame(['students' => 2, 'parents' => 0], $json['other']);
    }

    public function test_feed_rows_name_their_place_for_filtering(): void
    {
        $this->seen('u:'.$this->staff()->id);

        $this->assertSame('campus', $this->fetch()->json('feed.0.place_key'));
    }

    public function test_store_failure_reports_unavailable_not_zero(): void
    {
        $this->app->instance(PresenceStore::class, new class implements PresenceStore
        {
            public function put(string $member, array $entry): void {}

            public function forget(string $member): void {}

            public function since(int $timestamp): array
            {
                throw new \RuntimeException('redis down');
            }
        });

        $response = $this->fetch()->assertOk();

        $this->assertFalse($response->json('available'));
        $this->assertNull($response->json('counts'));
    }

    public function test_tab_is_offered_only_when_switched_on(): void
    {
        foreach ([true, false] as $on) {
            $this->tab($on);
            $this->actingAs($this->viewer())->withSession(['mfa_verified_at' => now()->toIso8601String()])
                ->get(route('atlas.watchtower.index'))
                ->assertInertia(fn (\Inertia\Testing\AssertableInertia $page) => $page->where('can.liveAccess', $on));
        }
    }

    public function test_viewing_is_audit_logged_once_an_hour(): void
    {
        $viewer = $this->viewer();
        $this->actingAs($viewer)->withSession(['mfa_verified_at' => now()->toIso8601String()]);

        $this->getJson(route('atlas.watchtower.live-access'))->assertOk();
        $this->getJson(route('atlas.watchtower.live-access'))->assertOk();

        $this->assertSame(1, AuditLog::where('action', 'watchtower.live_access.viewed')->count());
    }
}

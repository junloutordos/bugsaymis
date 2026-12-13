<?php

namespace Tests\Feature\Atlas\LiveAccess;

use App\Models\Atlas\AtlasPresenceHourly;
use App\Models\SystemSetting;
use App\Services\Atlas\LiveAccess\LiveAccessHistory;
use App\Services\Atlas\LiveAccess\PresenceStore;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PresenceHistoryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-15 10:20:00');
        $this->collect(true);
    }

    private function collect(bool $on): void
    {
        SystemSetting::updateOrCreate(['key' => 'watchtower.live_access_collect'], ['value' => $on, 'group' => 'atlas']);
        Cache::flush();
    }

    public function test_command_does_not_touch_the_store_while_collection_is_off(): void
    {
        $this->collect(false);
        $this->app->instance(PresenceStore::class, $this->mock(PresenceStore::class, fn ($m) => $m->shouldNotReceive('since')));

        $this->artisan('atlas:presence-snapshot')->assertSuccessful();
    }

    public function test_command_survives_an_unreachable_store(): void
    {
        $this->app->instance(PresenceStore::class, $this->mock(PresenceStore::class, fn ($m) => $m->shouldReceive('since')->andThrow(new \RuntimeException('redis down'))));

        $this->artisan('atlas:presence-snapshot')->expectsOutputToContain('unavailable')->assertSuccessful();
    }

    private function seen(string $member, string $subject, array $over = []): void
    {
        app(PresenceStore::class)->put($member, $over + [
            'subject' => $subject, 'audience' => 'staff', 'device' => 'desktop', 'os' => 'Windows',
            'place_key' => 'campus', 'place_label' => 'Campus', 'lat' => 8.9, 'lon' => 125.6, 'campus' => true,
            'at' => now()->timestamp,
        ]);
    }

    private function all(string $audience = 'staff'): ?AtlasPresenceHourly
    {
        return AtlasPresenceHourly::where(['audience' => $audience, 'device' => 'all', 'os' => 'all'])->first();
    }

    public function test_snapshot_is_idempotent_and_keeps_the_higher_peak(): void
    {
        foreach ([1, 2, 3] as $i) {
            $this->seen("m{$i}", "u:{$i}");
        }
        app(LiveAccessHistory::class)->capture();
        $rows = AtlasPresenceHourly::count();

        app()->forgetInstance(PresenceStore::class);
        $this->seen('m1', 'u:1');
        $this->artisan('atlas:presence-snapshot')->assertSuccessful();

        $this->assertSame($rows, AtlasPresenceHourly::count());
        $this->assertSame(3, $this->all()->peak_people);
        $this->assertSame('2026-12-15 10:00:00', $this->all()->hour_bucket->format('Y-m-d H:i:s'));
    }

    public function test_one_person_on_two_devices_counts_once_in_the_all_row(): void
    {
        $this->seen('m1', 'u:1');
        $this->seen('m2', 'u:1', ['device' => 'phone', 'os' => 'Android']);

        app(LiveAccessHistory::class)->capture();

        $this->assertSame(1, $this->all()->peak_people);
        $this->assertSame(2, $this->all()->peak_sessions);
        $this->assertSame(1, AtlasPresenceHourly::where('device', 'phone')->value('peak_people'));
    }

    public function test_entries_older_than_5_minutes_are_not_counted(): void
    {
        $this->seen('old', 'u:1', ['at' => now()->subMinutes(6)->timestamp]);

        app(LiveAccessHistory::class)->capture();

        $this->assertSame(0, AtlasPresenceHourly::count());
    }

    public function test_rows_older_than_13_months_are_trimmed(): void
    {
        foreach (['2025-10-01 00:00:00', '2026-11-01 00:00:00'] as $bucket) {
            AtlasPresenceHourly::create(['hour_bucket' => $bucket, 'place_key' => 'campus', 'place_label' => 'Campus', 'campus' => true, 'audience' => 'staff', 'device' => 'all', 'os' => 'all', 'peak_sessions' => 1, 'peak_people' => 1]);
        }

        app(LiveAccessHistory::class)->capture();

        $this->assertSame(1, AtlasPresenceHourly::count());
    }

    public function test_no_column_holds_a_user_or_subject_id(): void
    {
        $this->assertEqualsCanonicalizing(
            ['id', 'hour_bucket', 'place_key', 'place_label', 'lat', 'lon', 'campus', 'audience', 'device', 'os', 'peak_sessions', 'peak_people'],
            Schema::getColumnListing('atlas_presence_hourly'),
        );
    }
}

<?php

namespace Tests\Feature\Status;

use App\Models\Status\Component;
use App\Models\Status\Incident;
use App\Models\Status\IncidentUpdate;
use App\Models\Status\Maintenance;
use App\Services\Status\StatusPublisher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class StatusPublisherTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('status');
        config(['services.status.distribution_id' => 'EDIST123']);
    }

    private function publisher(array &$invalidations = []): StatusPublisher
    {
        return new StatusPublisher(function (string $path) use (&$invalidations) { $invalidations[] = $path; });
    }

    private function incident(array $over = [], array $slugs = ['signin']): Incident
    {
        $incident = Incident::create(array_merge([
            'title' => 'Sign-in is slow', 'status' => 'investigating', 'impact' => 'major', 'auto' => false, 'started_at' => now()->subHour(),
        ], $over));
        $incident->components()->attach(Component::whereIn('slug', $slugs)->pluck('id'));
        IncidentUpdate::create(['incident_id' => $incident->id, 'status' => $incident->status, 'body' => 'Looking into it.', 'created_at' => now()->subHour()]);

        return $incident;
    }

    private function published(): array
    {
        return json_decode(Storage::disk('status')->get('incidents.json'), true);
    }

    public function test_the_status_disk_is_really_configured_as_s3_and_storage_link_is_untouched(): void
    {
        // Storage::fake() would hide a missing disk, so read the real config.
        $this->assertSame('s3', config('filesystems.disks.status.driver'));
        foreach (array_keys(config('filesystems.links')) as $target) {
            $this->assertNotSame('status', $target);
        }
    }

    public function test_the_document_matches_the_public_contract_exactly(): void
    {
        $this->incident();
        Maintenance::create(['title' => 'DB upgrade', 'body' => 'Short.', 'starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addHour()])
            ->components()->attach(Component::where('slug', 'web')->value('id'));

        $this->publisher()->publish();
        $doc = $this->published();

        $this->assertEqualsCanonicalizing(['generatedAt', 'incidents', 'maintenances'], array_keys($doc));
        $this->assertEqualsCanonicalizing(
            ['id', 'title', 'status', 'impact', 'componentIds', 'startedAt', 'resolvedAt', 'auto', 'updates'],
            array_keys($doc['incidents'][0]),
        );
        $this->assertSame(['signin'], $doc['incidents'][0]['componentIds']);
        $this->assertNull($doc['incidents'][0]['resolvedAt']);
        $this->assertEqualsCanonicalizing(['status', 'body', 'at'], array_keys($doc['incidents'][0]['updates'][0]));
        $this->assertEqualsCanonicalizing(['id', 'title', 'body', 'componentIds', 'startsAt', 'endsAt', 'status'], array_keys($doc['maintenances'][0]));
        $this->assertSame('scheduled', $doc['maintenances'][0]['status']);
        $this->assertSame(['web'], $doc['maintenances'][0]['componentIds']);
    }

    public function test_timestamps_are_iso_8601_utc(): void
    {
        $this->incident();
        $this->publisher()->publish();
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?Z$/', $this->published()['incidents'][0]['startedAt']);
    }

    public function test_user_text_is_stored_raw_and_not_html_escaped(): void
    {
        $this->incident(['title' => 'Slow <b>sign-in</b> & more']);
        $this->publisher()->publish();
        $this->assertSame('Slow <b>sign-in</b> & more', $this->published()['incidents'][0]['title']);
    }

    public function test_only_the_last_90_days_of_resolved_incidents_are_published_but_active_ones_always(): void
    {
        $this->incident(['title' => 'Recent', 'status' => 'resolved', 'started_at' => now()->subDays(10), 'resolved_at' => now()->subDays(10)]);
        $this->incident(['title' => 'Ancient', 'status' => 'resolved', 'started_at' => now()->subDays(200), 'resolved_at' => now()->subDays(199)]);
        $this->incident(['title' => 'Long running', 'started_at' => now()->subDays(120)]);

        $this->publisher()->publish();
        $titles = array_column($this->published()['incidents'], 'title');

        $this->assertEqualsCanonicalizing(['Recent', 'Long running'], $titles);
    }

    public function test_completed_maintenance_older_than_a_day_is_dropped(): void
    {
        Maintenance::create(['title' => 'Old', 'starts_at' => now()->subDays(5), 'ends_at' => now()->subDays(5)->addHour()]);
        Maintenance::create(['title' => 'Just ended', 'starts_at' => now()->subHours(3), 'ends_at' => now()->subHour()]);

        $this->publisher()->publish();

        $this->assertSame(['Just ended'], array_column($this->published()['maintenances'], 'title'));
    }

    public function test_it_invalidates_the_cached_file_after_writing(): void
    {
        $calls = [];
        $this->publisher($calls)->publish();
        $this->assertSame(['/incidents.json'], $calls);
    }

    public function test_it_skips_invalidation_when_no_distribution_is_configured(): void
    {
        config(['services.status.distribution_id' => null]);
        $calls = [];
        $this->publisher($calls)->publish();
        $this->assertSame([], $calls);
    }

    public function test_a_failed_write_is_logged_and_does_not_throw(): void
    {
        $disk = \Mockery::mock();
        $disk->shouldReceive('put')->andReturn(false);
        Storage::shouldReceive('disk')->with('status')->andReturn($disk);
        Log::spy();

        $this->publisher()->publish();

        Log::shouldHaveReceived('error')->once();
    }

    public function test_an_exception_while_writing_is_logged_and_does_not_throw(): void
    {
        $disk = \Mockery::mock();
        $disk->shouldReceive('put')->andThrow(new \RuntimeException('s3 down'));
        Storage::shouldReceive('disk')->with('status')->andReturn($disk);
        Log::spy();

        $this->publisher()->publish();

        Log::shouldHaveReceived('error')->once();
    }

    public function test_the_content_type_and_cache_headers_are_set_for_json(): void
    {
        $disk = \Mockery::mock();
        $disk->shouldReceive('put')->once()->withArgs(function ($path, $body, $options) {
            return $path === 'incidents.json'
                && ($options['ContentType'] ?? null) === 'application/json'
                && ($options['CacheControl'] ?? null) === 'max-age=30';
        })->andReturn(true);
        Storage::shouldReceive('disk')->with('status')->andReturn($disk);

        $this->publisher()->publish();
    }
}

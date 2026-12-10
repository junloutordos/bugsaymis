<?php

namespace Tests\Feature\Status;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Secret-guarded deep probe used by the external status prober. */
class ProbeEndpointTest extends TestCase
{
    use RefreshDatabase;

    private function probe(?string $secret = 's3cret')
    {
        return $this->withHeaders($secret === null ? [] : ['X-Atlas-Probe' => $secret])->getJson('/api/_probe');
    }

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.status_probe.secret' => 's3cret']);
        Storage::fake('s3');
    }

    public function test_the_probe_is_stateless_so_it_never_opens_a_session(): void
    {
        $response = $this->probe()->assertOk();
        $response->assertCookieMissing(config('session.cookie'));
        $this->assertSame(0, \DB::table('sessions')->count());
    }

    public function test_missing_header_returns_404(): void
    {
        $this->probe(null)->assertNotFound();
    }

    public function test_wrong_secret_returns_404(): void
    {
        $this->probe('nope')->assertNotFound();
    }

    public function test_unconfigured_secret_returns_404_even_with_empty_header(): void
    {
        config(['services.status_probe.secret' => null]);
        $this->probe('')->assertNotFound();
    }

    public function test_valid_secret_returns_only_component_keys_with_ok_values(): void
    {
        $response = $this->probe()->assertOk();
        $data = $response->json();

        $this->assertEqualsCanonicalizing(['database', 'redis', 'queue', 'storage'], array_keys($data));
        foreach ($data as $value) {
            $this->assertContains($value, ['ok', 'degraded', 'fail']);
        }
        $this->assertStringNotContainsString('error', strtolower($response->getContent()));
    }

    public function test_database_failure_reports_fail_not_500(): void
    {
        DB::shouldReceive('select')->andThrow(new \RuntimeException('connection refused'));
        DB::shouldReceive('table')->andThrow(new \RuntimeException('connection refused'));

        $response = $this->probe()->assertOk();
        $this->assertSame('fail', $response->json('database'));
        $this->assertStringNotContainsString('refused', $response->getContent());
    }

    public function test_storage_failure_reports_fail(): void
    {
        $disk = \Mockery::mock();
        $disk->shouldReceive('put')->andReturn(false);
        Storage::shouldReceive('disk')->with('s3')->andReturn($disk);

        $this->assertSame('fail', $this->probe()->assertOk()->json('storage'));
    }

    public function test_many_failed_jobs_report_queue_degraded(): void
    {
        $rows = [];
        for ($i = 0; $i < 51; $i++) {
            $rows[] = ['uuid' => (string) \Illuminate\Support\Str::uuid(), 'connection' => 'redis', 'queue' => 'default', 'payload' => '{}', 'exception' => 'x', 'failed_at' => now()];
        }
        DB::table('failed_jobs')->insert($rows);

        $this->assertSame('degraded', $this->probe()->assertOk()->json('queue'));
    }

    public function test_old_failed_jobs_do_not_keep_the_queue_degraded(): void
    {
        $rows = [];
        for ($i = 0; $i < 60; $i++) {
            $rows[] = ['uuid' => (string) \Illuminate\Support\Str::uuid(), 'connection' => 'redis', 'queue' => 'default', 'payload' => '{}', 'exception' => 'x', 'failed_at' => now()->subDays(3)];
        }
        DB::table('failed_jobs')->insert($rows);

        $this->assertSame('ok', $this->probe()->assertOk()->json('queue'));
    }

    public function test_endpoint_is_throttled(): void
    {
        for ($i = 0; $i < 30; $i++) {
            $this->probe()->assertOk();
        }
        $this->probe()->assertStatus(429);
    }

    public function test_api_ping_is_public_static_and_leaks_nothing(): void
    {
        $this->getJson('/api/ping')->assertOk()->assertExactJson(['status' => 'ok']);
    }
}

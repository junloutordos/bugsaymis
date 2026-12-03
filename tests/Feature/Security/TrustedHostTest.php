<?php

namespace Tests\Feature\Security;

use App\Http\Middleware\TrustKnownHosts;
use Illuminate\Http\Request;
use Tests\TestCase;

class TrustedHostTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // The framework skips host checks under test; switch them on for these requests.
        $this->app->bind(TrustKnownHosts::class, fn ($app) => new class($app) extends TrustKnownHosts
        {
            protected function shouldSpecifyTrustedHosts()
            {
                return true;
            }
        });
    }

    protected function tearDown(): void
    {
        Request::setTrustedHosts([]);
        parent::tearDown();
    }

    public function test_known_hosts_are_served(): void
    {
        foreach (['mis.crc.pshs.edu.ph', 'status.bugsaymis.online', 'localhost', '127.0.0.1'] as $host) {
            $this->get("http://{$host}/login")->assertOk();
        }
    }

    public function test_an_unknown_host_is_refused(): void
    {
        foreach (['evil.example', 'mis.crc.pshs.edu.ph.evil.example', 'aws.bugsaymis.online'] as $host) {
            $this->assertContains($this->get("http://{$host}/login")->status(), [400, 404], $host);
        }
    }

    public function test_health_checks_and_biometric_terminals_are_not_host_checked(): void
    {
        $this->get('http://10.0.1.5/health')->assertOk();
        $this->assertNotContains($this->get('http://10.0.1.5/iclock/getrequest?SN=x')->status(), [400, 404]);
    }
}

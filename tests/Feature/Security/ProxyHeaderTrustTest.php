<?php

namespace Tests\Feature\Security;

use Tests\TestCase;

/** Security assessment 2026-12-02: trustProxies('*') let a client forge its IP (rate limits) and the host in generated URLs. */
class ProxyHeaderTrustTest extends TestCase
{
    public function test_forged_forwarded_for_does_not_reset_the_rate_limit(): void
    {
        $first = (int) $this->getJson('/api/ping', ['X-Forwarded-For' => '203.0.113.1'])->headers->get('X-RateLimit-Remaining');
        $second = (int) $this->getJson('/api/ping', ['X-Forwarded-For' => '203.0.113.2'])->headers->get('X-RateLimit-Remaining');

        $this->assertSame($first - 1, $second);
    }

    public function test_forged_forwarded_host_does_not_change_generated_urls(): void
    {
        $location = $this->get('/dashboard', ['X-Forwarded-Host' => 'evil.example'])->headers->get('Location');

        $this->assertStringNotContainsString('evil.example', (string) $location);
    }

    public function test_https_from_the_load_balancer_is_still_detected(): void
    {
        $location = $this->get('/dashboard', ['X-Forwarded-Proto' => 'https'])->headers->get('Location');

        $this->assertStringStartsWith('https://', (string) $location);
    }
}

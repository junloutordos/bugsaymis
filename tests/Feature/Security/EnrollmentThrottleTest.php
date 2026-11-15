<?php

namespace Tests\Feature\Security;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Security audit 2026-11-15: the public /enroll form had no rate limit. */
class EnrollmentThrottleTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_enrollment_submission_is_rate_limited_per_ip(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->postJson('/enroll', [])->assertStatus(422); // invalid, but counted
        }

        $this->postJson('/enroll', [])->assertStatus(429);
    }
}

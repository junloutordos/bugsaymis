<?php

namespace Tests\Feature;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class GoogleOauthThrottleTest extends TestCase
{
    public function test_limiter_allows_a_campus_worth_of_sign_ins_per_ip(): void
    {
        $limit = RateLimiter::limiter('google-oauth')(Request::create('/auth/google', 'GET', [], [], [], ['REMOTE_ADDR' => '203.0.113.9']));

        $this->assertSame(600, $limit->maxAttempts);
        $this->assertSame('203.0.113.9', $limit->key);
    }

    public function test_all_google_sign_in_routes_use_the_named_limiter(): void
    {
        foreach (['auth.google', 'auth.google.callback', 'student-portal.auth.google'] as $name) {
            $this->assertContains('throttle:google-oauth', Route::getRoutes()->getByName($name)->gatherMiddleware(), $name);
        }
    }
}

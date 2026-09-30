<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Services\AuditLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request as HttpRequest;
use Tests\TestCase;

class AuditLoggerUrlTest extends TestCase
{
    use RefreshDatabase;

    private function auditFrom(string $uri): AuditLog
    {
        $this->app->instance('request', HttpRequest::create($uri, 'GET'));

        return AuditLogger::log(['action' => 'login']);
    }

    public function test_oauth_callback_logs_only_the_path_never_the_code_or_state(): void
    {
        $long = 'http://localhost/auth/google/callback?state=' . str_repeat('s', 40)
            . '&code=' . str_repeat('c', 120)
            . '&scope=' . urlencode(str_repeat('https://www.googleapis.com/auth/userinfo.email ', 4))
            . '&authuser=0&hd=crc.pshs.edu.ph&iss=https%3A%2F%2Faccounts.google.com&prompt=none';

        $log = $this->auditFrom($long);

        $this->assertSame('http://localhost/auth/google/callback', $log->url);
    }

    public function test_any_other_over_long_url_is_capped_instead_of_throwing(): void
    {
        $log = $this->auditFrom('http://localhost/reports?filter=' . str_repeat('x', 600));

        $this->assertSame(255, mb_strlen($log->url));
    }

    public function test_short_urls_are_stored_unchanged(): void
    {
        $log = $this->auditFrom('http://localhost/hr/leave?status=pending');

        $this->assertSame('http://localhost/hr/leave?status=pending', $log->url);
    }
}

<?php

namespace Tests\Feature\Errors;

use App\Support\Errors\ErrorRenderer;
use Illuminate\Http\Request;
use ReflectionMethod;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/** The page shown when nothing in the app can render an error (nginx 502/504, or a failed error page). */
class StaticFallbackTest extends TestCase
{
    public function test_the_static_page_needs_nothing_from_the_app(): void
    {
        $html = (string) file_get_contents(public_path('errors/unavailable.html'));

        $this->assertStringContainsString('Atlas is restarting', $html);
        $this->assertDoesNotMatchRegularExpression('#<script[^>]+src=#i', $html, 'no external scripts');
        $this->assertDoesNotMatchRegularExpression('#<link[^>]+stylesheet#i', $html, 'no external stylesheets');
    }

    public function test_nginx_serves_it_for_gateway_errors_without_hiding_laravels_own_503(): void
    {
        $conf = (string) file_get_contents(base_path('docker/nginx-app.conf'));

        $this->assertStringContainsString('error_page 502 503 504 /errors/unavailable.html;', $conf);
        $this->assertMatchesRegularExpression('#location = /errors/unavailable\.html \{\s*internal;#', $conf);
        $this->assertStringNotContainsString('fastcgi_intercept_errors on', $conf, 'the in-app maintenance page is a PHP 503 and must reach the browser');
    }

    private function lastResort(\Throwable $e, Request $request)
    {
        $m = new ReflectionMethod(ErrorRenderer::class, 'lastResort');

        return $m->invoke(null, $e, $request);
    }

    public function test_the_last_resort_is_the_static_page_for_browser_visits_that_hit_a_server_error(): void
    {
        $res = $this->lastResort(new \RuntimeException('db down'), Request::create('/some/page'));

        $this->assertSame(503, $res->getStatusCode());
        $this->assertStringContainsString('Atlas is restarting', $res->getContent());
    }

    public function test_the_last_resort_stays_out_of_json_api_and_client_errors(): void
    {
        $json = Request::create('/x', 'GET', [], [], [], ['HTTP_ACCEPT' => 'application/json']);

        $this->assertNull($this->lastResort(new \RuntimeException('x'), $json));
        $this->assertNull($this->lastResort(new \RuntimeException('x'), Request::create('/api/thing')));
        $this->assertNull($this->lastResort(new HttpException(404), Request::create('/missing')));
    }
}

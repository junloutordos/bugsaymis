<?php

namespace Tests\Unit\Errors;

use App\Models\User;
use App\Support\Errors\ErrorCatalog;
use App\Support\Errors\ErrorPayload;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Session\TokenMismatchException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\TestCase;

class ErrorPayloadTest extends TestCase
{
    public function test_status_mapping(): void
    {
        $this->assertSame(404, ErrorPayload::statusFor(new ModelNotFoundException));
        $this->assertSame(419, ErrorPayload::statusFor(new TokenMismatchException));
        $this->assertSame(403, ErrorPayload::statusFor(new AuthorizationException('no')));
        $this->assertSame(429, ErrorPayload::statusFor(new HttpException(429)));
        $this->assertSame(500, ErrorPayload::statusFor(new \RuntimeException('x')));
    }

    public function test_custom_abort_message_is_preserved_for_422(): void
    {
        $p = ErrorPayload::fromThrowable(new HttpException(422, 'Only draft or returned activities can be edited.'));
        $this->assertSame('Only draft or returned activities can be edited.', $p['message']);
        $this->assertSame(422, $p['status']);
        $this->assertStringStartsWith('ERR-', $p['reference']);
        $this->assertNotEmpty($p['fixes']);
    }

    public function test_not_found_uses_catalog_text_not_route_name(): void
    {
        $p = ErrorPayload::fromThrowable(new NotFoundHttpException('The route secret/admin could not be found.'));
        $this->assertSame(ErrorCatalog::for(404)['message'], $p['message']);
        $this->assertStringNotContainsString('secret', json_encode($p));
    }

    public function test_500_hides_internal_message_and_debug_from_regular_user(): void
    {
        $e = new QueryException('mysql', 'select * from users where id = ?', [1], new \Exception('SQLSTATE[42S02] Table missing'));
        $p = ErrorPayload::fromThrowable($e, null);
        $this->assertSame(ErrorCatalog::for(500)['message'], $p['message']);
        $this->assertArrayNotHasKey('debug', $p);
        $this->assertStringNotContainsString('SQLSTATE', json_encode($p));
        $this->assertStringNotContainsString('select *', json_encode($p));
    }

    public function test_debug_present_for_error_report_managers_without_trace_or_bindings(): void
    {
        $user = \Mockery::mock(User::class)->makePartial();
        $user->shouldReceive('hasPermission')->with('error-reports.manage')->andReturn(true);
        $e = new QueryException('mysql', 'select * from users where id = ?', [42], new \Exception('SQLSTATE[42S02]'));
        $p = ErrorPayload::fromThrowable($e, $user);
        $this->assertArrayHasKey('debug', $p);
        $this->assertSame(QueryException::class, $p['debug']['exception']);
        $this->assertArrayNotHasKey('trace', $p['debug']);
        $this->assertStringNotContainsString('42', json_encode(array_diff_key($p['debug'], ['location' => 1, 'sql_code' => 1])));
    }

    public function test_429_exposes_retry_after(): void
    {
        $p = ErrorPayload::fromThrowable(new HttpException(429, '', null, ['Retry-After' => '30']));
        $this->assertSame(30, $p['retry_after']);
    }

    public function test_405_does_not_leak_route_details(): void
    {
        $p = ErrorPayload::fromThrowable(new HttpException(405, 'The GET method is not supported for route hr/leave/store. Supported methods: POST.'));
        $this->assertStringNotContainsString('leave', json_encode($p));
    }
}

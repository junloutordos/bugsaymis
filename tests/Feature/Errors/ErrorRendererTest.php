<?php

namespace Tests\Feature\Errors;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class ErrorRendererTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Route::middleware('web')->group(function () {
            Route::get('/_t/boom', fn () => throw new \RuntimeException('secret internal detail'));
            Route::post('/_t/boom', fn () => throw new \RuntimeException('secret internal detail'));
            Route::get('/_t/deny', fn () => abort(403));
            Route::post('/_t/unprocessable', fn () => abort(422, 'Only draft activities can be edited.'));
        });
        Route::middleware('api')->get('/api/_t/boom', fn () => throw new \RuntimeException('x'));
    }

    private function user(bool $manager = false): User
    {
        $user = User::factory()->create();
        if ($manager) {
            $perm = Permission::firstOrCreate(['name' => 'error-reports.manage'], ['module' => 'Error Reports', 'description' => 'x']);
            $role = Role::create(['name' => 'MisTester_'.uniqid()]);
            $role->permissions()->attach($perm->id);
            $user->roles()->attach($role->id);
        }

        return $user;
    }

    public function test_json_500_has_payload_and_no_leak_for_regular_user(): void
    {
        $r = $this->actingAs($this->user())->getJson('/_t/boom');
        $r->assertStatus(500)->assertJsonStructure(['status', 'code', 'title', 'message', 'fixes', 'reference'])->assertJsonMissingPath('debug');
        $this->assertStringNotContainsString('secret internal detail', $r->getContent());
    }

    public function test_json_500_includes_debug_for_error_report_manager(): void
    {
        $r = $this->actingAs($this->user(true))->getJson('/_t/boom');
        $r->assertStatus(500)->assertJsonPath('debug.exception', \RuntimeException::class);
        $this->assertStringNotContainsString('secret internal detail', $r->getContent());
    }

    public function test_custom_422_abort_message_survives_in_json(): void
    {
        $this->actingAs($this->user())->postJson('/_t/unprocessable')
            ->assertStatus(422)->assertJsonPath('message', 'Only draft activities can be edited.');
    }

    public function test_inertia_post_failure_redirects_back_with_error_payload(): void
    {
        $r = $this->actingAs($this->user())->withHeader('X-Inertia', 'true')->from('/somewhere')->post('/_t/boom');
        $r->assertRedirect('/somewhere');
        $r->assertSessionHas('error_payload.status', 500);
        // Must take Inertia's error path (onError), never onSuccess.
        $r->assertSessionHasErrors('_error');
    }

    public function test_inertia_get_403_renders_error_screen_with_status(): void
    {
        $version = app(\App\Http\Middleware\HandleInertiaRequests::class)->version(request());
        $r = $this->actingAs($this->user())->withHeaders(['X-Inertia' => 'true', 'X-Inertia-Version' => (string) $version])->get('/_t/deny');
        $r->assertStatus(403)->assertJsonPath('component', 'Errors/ErrorScreen')->assertJsonPath('props.error.code', 'forbidden');
    }

    public function test_unmatched_route_renders_error_screen_without_session(): void
    {
        $r = $this->get('/definitely/not/a/route');
        $r->assertStatus(404);
        $this->assertStringContainsString('Errors\/ErrorScreen', $r->getContent());
    }

    public function test_api_routes_are_left_untouched(): void
    {
        $r = $this->getJson('/api/_t/boom');
        $r->assertStatus(500);
        $r->assertJsonMissingPath('reference');
    }

    public function test_inertia_csrf_419_is_left_to_the_session_expired_handler(): void
    {
        Route::middleware('web')->post('/_t/csrf', fn () => throw new \Illuminate\Session\TokenMismatchException);
        $r = $this->actingAs($this->user())->withHeader('X-Inertia', 'true')->from('/somewhere')->post('/_t/csrf');
        $r->assertStatus(419);
    }

    public function test_renderer_falls_back_to_the_static_page_when_building_the_payload_fails(): void
    {
        $request = new class extends \Illuminate\Http\Request {
            public function user($guard = null) { throw new \RuntimeException('db down'); }
        };
        // Nothing can render the Inertia page, so a browser visit gets the self-contained static page instead of Laravel's bare default.
        $res = \App\Support\Errors\ErrorRenderer::render(new \RuntimeException('x'), $request);
        $this->assertSame(503, $res->getStatusCode());
        $this->assertStringContainsString('Atlas is restarting', $res->getContent());
    }
}

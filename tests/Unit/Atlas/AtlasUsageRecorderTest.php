<?php

namespace Tests\Unit\Atlas;

use App\Models\Role;
use App\Models\User;
use App\Services\Atlas\Usage\ArrayUsageBuffer;
use App\Services\Atlas\Usage\AtlasUsageRecorder;
use App\Services\Atlas\Usage\UsageBuffer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

class AtlasUsageRecorderTest extends TestCase
{
    use RefreshDatabase;

    private ArrayUsageBuffer $buffer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buffer = new ArrayUsageBuffer();
    }

    private function recorder(?UsageBuffer $buffer = null): AtlasUsageRecorder
    {
        return new AtlasUsageRecorder($buffer ?? $this->buffer, app(\App\Services\Atlas\AtlasModuleResolver::class));
    }

    private function request(string $routeName, ?User $user): Request
    {
        $request = Request::create('/x', 'GET');
        $route = new Route('GET', '/x', fn () => 'ok');
        $route->name($routeName);
        $request->setRouteResolver(fn () => $route);
        $request->setUserResolver(fn () => $user);

        return $request;
    }

    private function user(string $roleName, ?string $accountType = 'employee'): User
    {
        $user = User::factory()->create(['account_type' => $accountType]);
        $user->roles()->attach(Role::create(['name' => $roleName.' '.uniqid()])->id);

        return $user->fresh();
    }

    private function fields(): array
    {
        $all = [];
        foreach ($this->buffer->hourKeys() as $hour) {
            $all += $this->buffer->peek($hour);
        }

        return $all;
    }

    public function test_records_staff_user_by_id(): void
    {
        $user = $this->user('Faculty');
        $this->recorder()->record($this->request('hr.leave.index', $user), new Response('', 200), 120, 30);

        $fields = $this->fields();
        $matching = array_filter(array_keys($fields), fn ($f) => str_contains($f, '|'.$user->id.'|') && str_ends_with($f, '|req'));
        $this->assertCount(1, $matching);
        $prefix = substr(array_values($matching)[0], 0, -4);
        $this->assertSame(1, $fields[$prefix.'|req']);
        $this->assertSame(120, $fields[$prefix.'|ms']);
        $this->assertSame(30, $fields[$prefix.'|dbms']);
    }

    public function test_student_goes_to_user_zero(): void
    {
        $user = $this->user('Student', 'student');
        $this->recorder()->record($this->request('hr.leave.index', $user), new Response('', 200), 10, 1);

        $keys = array_keys($this->fields());
        $this->assertNotEmpty($keys);
        foreach ($keys as $key) {
            [$module, $uid] = explode('|', $key);
            $this->assertSame('0', $uid);
        }
    }

    public function test_skips_polling_routes(): void
    {
        $user = $this->user('Administrator');
        foreach (['atlas.watchtower.active-users', 'atlas.watchtower.atlasgo-users', 'atlas.watchtower.users.activity', 'api.ping'] as $name) {
            $this->recorder()->record($this->request($name, $user), new Response('', 200), 10, 1);
        }
        $this->assertSame([], $this->fields());
    }

    public function test_skips_generated_route_names_and_health_endpoints(): void
    {
        $user = $this->user('Administrator');
        foreach (['generated::h8UoURHnD6U9Au6V', 'api.health', 'api.swr-agent.queue'] as $name) {
            $this->recorder()->record($this->request($name, $user), new Response('', 200), 10, 1);
        }
        $this->assertSame([], $this->fields());
    }

    public function test_skips_guest_and_unnamed_route(): void
    {
        $this->recorder()->record($this->request('hr.leave.index', null), new Response('', 200), 10, 1);
        $request = Request::create('/x', 'GET');
        $request->setUserResolver(fn () => $this->user('Faculty'));
        $this->recorder()->record($request, new Response('', 200), 10, 1);
        $this->assertSame([], $this->fields());
    }

    public function test_counts_error_for_5xx(): void
    {
        $user = $this->user('Faculty');
        $this->recorder()->record($this->request('hr.leave.index', $user), new Response('', 500), 10, 1);

        $errKeys = array_filter(array_keys($this->fields()), fn ($f) => str_ends_with($f, '|err'));
        $this->assertCount(1, $errKeys);
    }

    public function test_all_metrics_are_written_in_one_buffer_call(): void
    {
        $counting = new class extends ArrayUsageBuffer {
            public int $manyCalls = 0;

            public int $singleCalls = 0;

            public function increment(string $hourKey, string $field, int $by = 1): void
            {
                $this->singleCalls++;
                parent::increment($hourKey, $field, $by);
            }

            public function incrementMany(string $hourKey, array $fields): void
            {
                $this->manyCalls++;
                parent::incrementMany($hourKey, $fields);
            }
        };

        $this->recorder($counting)->record($this->request('hr.leave.index', $this->user('Faculty')), new Response('', 500), 120, 30);

        $this->assertSame(1, $counting->manyCalls);
        $this->assertSame(0, $counting->singleCalls);
        $this->assertCount(4, $counting->peek($counting->hourKeys()[0])); // req, err, ms, dbms
    }

    public function test_swallows_buffer_exception(): void
    {
        $throwing = new class implements UsageBuffer {
            public function increment(string $hourKey, string $field, int $by = 1): void
            {
                throw new \RuntimeException('redis down');
            }

            public function incrementMany(string $hourKey, array $fields): void
            {
                throw new \RuntimeException('redis down');
            }

            public function drain(string $hourKey): array
            {
                return [];
            }

            public function hourKeys(): array
            {
                return [];
            }
        };

        $this->recorder($throwing)->record($this->request('hr.leave.index', $this->user('Faculty')), new Response('', 200), 10, 1);
        $this->assertTrue(true); // reaching here means nothing was thrown
    }
}

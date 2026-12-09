<?php

namespace Tests\Feature\Atlas;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Unnamed routes get a random "generated::…" name once routes are cached, which pollutes WatchTower usage.
 * Every route we own must be named; only framework/vendor routes may stay anonymous (the usage recorder skips them).
 */
class RouteNamingTest extends TestCase
{
    private const FRAMEWORK_URIS = ['up', 'broadcasting/auth'];

    public function test_every_application_route_has_a_name(): void
    {
        $unnamed = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($r) => $r->getName() === null)
            ->reject(fn ($r) => in_array($r->uri(), self::FRAMEWORK_URIS, true) || str_starts_with($r->uri(), 'livewire-'))
            ->map(fn ($r) => implode('|', $r->methods()).' '.$r->uri())
            ->values()->all();

        $this->assertSame([], $unnamed, 'Name these routes with ->name(...)');
    }
}

<?php

namespace Tests\Feature\RequestCenter;

use App\Models\RequestCenter\Setting;
use App\Services\HelpCenterService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The Request Center guides, their page mapping and spotlight tours. */
class HelpTest extends TestCase
{
    use RefreshDatabase;

    private const STAFF = ['request-center.queue.index', 'request-center.queue.show', 'request-center.counter.index',
        'request-center.collections.index', 'request-center.dashboard.index', 'request-center.settings.index'];

    private const REQUESTER = ['request-center.public.create', 'request-center.public.track', 'request-center.my.index', 'student-portal.requests.index'];

    public function test_every_page_opens_its_guide_and_has_a_tour(): void
    {
        $svc = app(HelpCenterService::class);

        foreach (['request-center' => self::STAFF, 'requesting-school-records' => self::REQUESTER] as $slug => $routes) {
            foreach ($routes as $route) {
                $this->assertSame($slug, $svc->forRoute($route)['slug'] ?? null, "wrong guide for {$route}");
                $this->assertNotEmpty($svc->toursFor($svc->find($slug), $route), "no spotlight tour for {$route}");
            }
        }
    }

    public function test_the_waiting_room_screen_has_no_guide_button(): void
    {
        $this->assertNull(app(HelpCenterService::class)->forRoute('request-center.display'));
    }

    public function test_signed_out_visitors_get_only_the_requester_guide(): void
    {
        Setting::put('public_enabled', '1');

        $this->get(route('request-center.public.create'))->assertOk()
            ->assertInertia(fn ($p) => $p->where('help.slug', 'requesting-school-records')->where('help.fullUrl', null));

        $this->getJson(route('help.public', 'requesting-school-records'))->assertOk();
        $this->getJson(route('help.public', 'request-center'))->assertNotFound();
    }
}

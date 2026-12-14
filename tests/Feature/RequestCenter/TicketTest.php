<?php

namespace Tests\Feature\RequestCenter;

use App\Models\RequestCenter\Line;
use App\Models\RequestCenter\Setting;
use App\Models\RequestCenter\Ticket;
use App\Models\RequestCenter\Window;
use App\Services\RequestCenter\JoinCode;
use App\Services\RequestCenter\QueueDesk;
use App\Services\RequestCenter\QueuePush;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TicketTest extends TestCase
{
    use RefreshDatabase, MakesRequests;

    /** @var array<int,array{0:string,1:string}> pushes "sent" during the test: ticket code, title */
    private array $pushed = [];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-14 09:00', 'Asia/Manila'));
        $this->app->instance(QueuePush::class, new class($this->pushed) extends QueuePush
        {
            public function __construct(private array &$log) {}

            public function send(Ticket $ticket, string $title, string $body): void
            {
                $this->log[] = [$ticket->code, $title];
            }
        });
    }

    private function desk(): QueueDesk
    {
        return app(QueueDesk::class);
    }

    private function line(string $prefix = 'R'): Line
    {
        return Line::where('prefix', $prefix)->firstOrFail();
    }

    private function window(string $prefix = 'R'): Window
    {
        return $this->line($prefix)->windows()->firstOrFail();
    }

    private function join(string $prefix = 'R', bool $priority = false)
    {
        return $this->post(route('request-center.public.queue.store', app(JoinCode::class)->current()), ['line_id' => $this->line($prefix)->id, 'priority' => $priority]);
    }

    public function test_two_windows_share_one_line_and_call_different_tickets(): void
    {
        $second = $this->line()->windows()->create(['name' => 'Window 2', 'role_name' => 'Registrar']);
        $clerk = $this->staff('Registrar');
        $this->desk()->issue($this->line());
        $this->desk()->issue($this->line(), true);
        $this->desk()->issue($this->line());

        $this->assertSame('R-002', $this->desk()->callNext($this->window(), $clerk)->code); // priority first
        $this->assertSame('R-001', $this->desk()->callNext($second, $clerk)->code);
        $this->assertHttp(409, fn () => $this->desk()->callNext($second, $clerk));
        $this->assertSame('R-003', $this->desk()->finishAndCall($second->fresh(), $clerk)->code);

        Carbon::setTestNow(now()->addDay());
        $this->assertSame('R-001', $this->desk()->issue($this->line())->code);
        $this->assertSame(1, $this->desk()->waiting($this->line())->count());
    }

    public function test_sending_to_another_line_keeps_the_number_and_only_the_windows_role_operates(): void
    {
        $this->assertHttp(403, fn () => $this->desk()->callNext($this->window(), $this->staff('Cashier')));

        $this->desk()->issue($this->line(), true);
        $ticket = $this->desk()->callNext($this->window(), $this->staff('Registrar'));
        $this->desk()->transfer($ticket, $this->line('C'), $this->staff('Registrar'));

        $called = $this->desk()->callNext($this->window('C'), $this->staff('Cashier'));
        $this->assertSame(['R-001', true, $this->window('C')->id], [$called->code, $called->priority, $called->window_id]);
    }

    public function test_a_phone_joins_with_the_screen_code_and_gets_one_ticket(): void
    {
        $code = app(JoinCode::class)->current();
        $this->get(route('request-center.public.queue.join', $code))->assertOk()
            ->assertInertia(fn ($p) => $p->component('RequestCenter/Queue/Join')->where('expired', false)->has('lines', 2));

        $first = $this->join();
        $ticket = Ticket::sole();
        $first->assertRedirect(route('request-center.line.ticket', $ticket->token))->assertCookie('rc_ticket', $ticket->token);
        $this->assertSame(['phone', 'R-001'], [$ticket->source, $ticket->code]);

        $this->withCookie('rc_ticket', $ticket->token)->join()->assertRedirect(route('request-center.line.ticket', $ticket->token));
        $this->assertSame(1, Ticket::count());
    }

    public function test_an_old_code_or_a_closed_line_takes_no_one(): void
    {
        $code = app(JoinCode::class)->current();
        Carbon::setTestNow(now()->addMinutes(11));
        $this->get(route('request-center.public.queue.join', $code))->assertOk()->assertInertia(fn ($p) => $p->where('expired', true));
        $this->post(route('request-center.public.queue.store', $code), ['line_id' => $this->line()->id, 'priority' => false])->assertSessionHasErrors('line_id');

        $this->line()->update(['is_open' => false]);
        $this->join()->assertSessionHasErrors('line_id');
        $this->assertSame(0, Ticket::count());
    }

    public function test_the_phone_follows_its_place_then_its_turn(): void
    {
        $this->desk()->issue($this->line());
        $this->join();
        $ticket = Ticket::where('source', 'phone')->sole();
        $data = fn () => $this->getJson(route('request-center.line.data', $ticket->token))->assertOk()->json();

        $this->assertSame(['waiting', 1, null, null], [$data()['status'], $data()['ahead'], $data()['minutes'], $data()['window']]);
        $this->post(route('request-center.line.leave', Ticket::where('source', 'counter')->sole()->token))->assertRedirect();
        $this->assertSame(0, $data()['ahead']);

        $this->desk()->callNext($this->window(), $this->staff('Registrar'));
        $this->assertSame(['serving', 'Window 1'], [$data()['status'], $data()['window']]);
        $this->post(route('request-center.line.ack', $ticket->token))->assertRedirect();
        $this->assertNotNull($ticket->fresh()->acknowledged_at);
        $this->getJson(route('request-center.line.data', str_repeat('a', 48)))->assertNotFound();
    }

    public function test_the_wait_is_estimated_only_after_three_clients(): void
    {
        $clerk = $this->staff('Registrar');
        foreach (range(1, 3) as $n) {
            $this->desk()->issue($this->line());
            $ticket = $this->desk()->callNext($this->window(), $clerk);
            $this->assertNull($this->desk()->minutesFor($this->desk()->issue($this->line('C'))));
            Carbon::setTestNow(now()->addMinutes(4));
            $this->desk()->finish($ticket, $clerk);
        }
        $this->desk()->issue($this->line());
        $mine = $this->desk()->issue($this->line());

        $this->assertSame(8, $this->desk()->minutesFor($mine)); // one ahead plus my own turn, 4 minutes each
    }

    public function test_push_goes_only_to_browser_vendors_and_fires_on_the_turn_and_when_near(): void
    {
        $this->join();
        $ticket = Ticket::sole();
        $subscribe = fn (string $endpoint) => $this->postJson(route('request-center.line.notify', $ticket->token), ['endpoint' => $endpoint, 'keys' => ['p256dh' => 'k', 'auth' => 'a']]);

        $subscribe('https://169.254.169.254/latest/meta-data')->assertStatus(422);
        $subscribe('http://fcm.googleapis.com/x')->assertStatus(422);
        $subscribe('https://fcm.googleapis.com.evil.test/x')->assertStatus(422);
        $subscribe('https://web.push.apple.com/abc')->assertOk();

        $this->desk()->callNext($this->window(), $this->staff('Registrar'));
        $this->app->terminate();
        $this->assertSame([['R-001', 'It is your turn']], $this->pushed);

        $this->desk()->finish($ticket->fresh(), $this->staff('Registrar'));
        $this->assertNull($ticket->fresh()->push_subscription);
    }

    public function test_the_screen_needs_the_key_shows_no_names_and_offers_the_join_code(): void
    {
        $this->desk()->issue($this->line());
        $this->desk()->callNext($this->window(), $this->staff('Registrar'));
        $this->desk()->issue($this->line());

        $this->get(route('request-center.display', 'wrong'))->assertNotFound();
        $data = $this->getJson(route('request-center.display.data', Setting::get('display_key')))->assertOk()->json();
        $this->assertSame(['serving', 'lines', 'join'], array_keys($data));
        $this->assertSame(['code', 'window', 'called_at'], array_keys($data['serving'][0]));
        $this->assertSame(['name', 'waiting'], array_keys($data['lines'][0]));
        $this->assertSame(['R-002'], $data['lines'][0]['waiting']);
        $this->assertStringStartsWith('data:image/svg+xml;base64,', $data['join']);
    }

    public function test_counter_actions_work_over_http(): void
    {
        $window = $this->window();
        $this->actingAs($this->staff('Registrar'));
        $this->post(route('request-center.counter.issue'), ['line_id' => $this->line()->id, 'priority' => false])->assertSessionHasNoErrors()->assertSessionHas('ticket_id');
        $this->post(route('request-center.counter.issue'), ['line_id' => $this->line()->id, 'priority' => false]);
        $this->post(route('request-center.counter.call', $window))->assertSessionHasNoErrors();
        $ticket = Ticket::orderBy('id')->first();
        $this->post(route('request-center.counter.act', [$ticket, 'recall']))->assertSessionHasNoErrors();
        $this->post(route('request-center.counter.next', $window))->assertSessionHasNoErrors();
        $this->assertSame(['done', 'serving'], Ticket::orderBy('id')->pluck('status')->all());
        $this->post(route('request-center.counter.line', $this->line()), ['is_open' => false])->assertSessionHasNoErrors();
        $this->assertFalse($this->line()->is_open);
        $this->get(route('request-center.counter.index', ['window' => $window->id]))->assertOk()
            ->assertInertia(fn ($p) => $p->where('stats.served', 1)->has('join'));
        $this->actingAs($this->staff('Faculty'))->get(route('request-center.counter.index'))->assertForbidden();
    }

    public function test_line_windows_are_set_up_in_settings(): void
    {
        $this->actingAs($this->staff('Registrar'));
        $this->post(route('request-center.settings.lines.store'), ['name' => 'Guidance', 'prefix' => 'g', 'description' => '', 'is_active' => true])->assertSessionHasNoErrors();
        $line = Line::where('prefix', 'G')->firstOrFail();
        $this->post(route('request-center.settings.windows.store'), ['line_id' => $line->id, 'name' => 'Guidance desk', 'role_name' => 'Guidance', 'is_active' => true])->assertSessionHasErrors('role_name');
        $this->staff('Guidance');
        $this->actingAs($this->staff('Registrar'));
        $this->post(route('request-center.settings.windows.store'), ['line_id' => $line->id, 'name' => 'Guidance desk', 'role_name' => 'Guidance', 'is_active' => true])->assertSessionHasNoErrors();
        $this->assertSame(1, $line->windows()->count());
    }

    public function test_a_ticket_saved_to_the_home_screen_reopens_itself_and_a_missed_one_drops_its_alerts(): void
    {
        $this->join();
        $ticket = Ticket::sole();
        $this->getJson(route('request-center.line.manifest', $ticket->token))->assertOk()
            ->assertJson(['start_url' => route('request-center.line.ticket', $ticket->token, false), 'display' => 'standalone']);

        $ticket->update(['push_subscription' => ['endpoint' => 'https://web.push.apple.com/x', 'p256dh' => 'k', 'auth' => 'a']]);
        $this->desk()->callNext($this->window(), $this->staff('Registrar'));
        $this->desk()->noShow($ticket->fresh(), $this->staff('Registrar'));
        $this->assertNull($ticket->fresh()->push_subscription);
    }

    public function test_priority_asked_from_a_phone_waits_for_staff_to_confirm_it(): void
    {
        $this->desk()->issue($this->line());
        $this->join('R', true);
        $ticket = Ticket::where('source', 'phone')->sole();
        $this->assertSame([false, true], [$ticket->priority, $ticket->priority_requested]);
        $this->assertSame(1, $this->desk()->ahead($ticket->load('line'))); // still in arrival order
        $this->getJson(route('request-center.line.data', $ticket->token))->assertJson(['priority' => false, 'priority_requested' => true]);

        $this->actingAs($this->staff('Faculty'))->post(route('request-center.counter.priority', $ticket), ['approve' => true])->assertForbidden();
        $this->actingAs($this->staff('Registrar'))->post(route('request-center.counter.priority', $ticket), ['approve' => true])->assertSessionHasNoErrors();
        $this->assertSame([true, false], [$ticket->fresh()->priority, $ticket->fresh()->priority_requested]);
        $this->assertSame(0, $this->desk()->ahead($ticket->fresh()->load('line')));

        $second = $this->desk()->issue($this->line(), true, null, 'phone');
        $this->post(route('request-center.counter.priority', $second), ['approve' => false])->assertSessionHasNoErrors();
        $this->assertSame([false, false], [$second->fresh()->priority, $second->fresh()->priority_requested]);
        $this->assertTrue($this->desk()->issue($this->line(), true)->priority); // given by staff: no second step
    }

    public function test_only_the_lines_staff_print_a_slip_and_only_for_counter_numbers(): void
    {
        $counter = $this->desk()->issue($this->line());
        $this->join();
        $phone = Ticket::where('source', 'phone')->sole();

        $this->actingAs($this->staff('Cashier'))->get(route('request-center.counter.print', $counter))->assertForbidden();
        $this->actingAs($this->staff('Registrar'))->get(route('request-center.counter.print', $phone))->assertNotFound();
        $this->actingAs($this->staff('Registrar'))->get(route('request-center.counter.print', $counter))->assertOk();
    }

    private function assertHttp(int $status, \Closure $call): void
    {
        try {
            $call();
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame($status, $e->getStatusCode());

            return;
        }
        $this->fail("Expected HTTP {$status}.");
    }
}

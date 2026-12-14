<?php

namespace Tests\Feature\RequestCenter;

use App\Models\RequestCenter\Setting;
use App\Models\RequestCenter\Window;
use App\Services\RequestCenter\QueueDesk;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TicketTest extends TestCase
{
    use RefreshDatabase, MakesRequests;

    private function desk(): QueueDesk
    {
        return app(QueueDesk::class);
    }

    private function window(string $prefix): Window
    {
        return Window::where('prefix', $prefix)->firstOrFail();
    }

    public function test_numbers_restart_daily_and_priority_is_called_first(): void
    {
        $r = $this->window('R');
        $clerk = $this->staff('Registrar');
        $this->assertSame(['R-001', 'R-002'], [$this->desk()->issue($r)->code, $this->desk()->issue($r, true)->code]);

        $first = $this->desk()->callNext($r, $clerk);
        $this->assertSame('R-002', $first->code);
        $this->assertHttp(409, fn () => $this->desk()->callNext($r, $clerk));
        $this->desk()->finish($first, $clerk);
        $this->assertSame('R-001', $this->desk()->callNext($r, $clerk)->code);

        Carbon::setTestNow(now()->addDay());
        $this->assertSame('R-001', $this->desk()->issue($r)->code);
        $this->assertSame(1, $this->desk()->waiting($r)->count());
    }

    public function test_transfer_keeps_the_code_and_only_the_windows_role_operates_it(): void
    {
        [$r, $c] = [$this->window('R'), $this->window('C')];
        $this->assertHttp(403, fn () => $this->desk()->callNext($r, $this->staff('Cashier')));

        $ticket = $this->desk()->issue($r, true);
        $this->desk()->callNext($r, $this->staff('Registrar'));
        $this->desk()->transfer($ticket->fresh(), $c, $this->staff('Registrar'));

        $called = $this->desk()->callNext($c, $this->staff('Cashier'));
        $this->assertSame(['R-001', true], [$called->code, $called->priority]);
    }

    public function test_display_needs_the_key_and_shows_no_names(): void
    {
        $this->desk()->issue($this->window('R'));
        $this->desk()->callNext($this->window('R'), $this->staff('Registrar'));

        $this->get(route('request-center.display', 'wrong'))->assertNotFound();
        $data = $this->getJson(route('request-center.display.data', Setting::get('display_key')))->assertOk()->json();
        $this->assertSame(['serving', 'waiting'], array_keys($data));
        $this->assertSame(['code', 'window', 'called_at'], array_keys($data['serving'][0]));
    }

    public function test_counter_actions_work_over_http(): void
    {
        $r = $this->window('R');
        $this->actingAs($this->staff('Registrar'));
        $this->post(route('request-center.counter.issue'), ['window_id' => $r->id, 'priority' => false])->assertSessionHasNoErrors();
        $this->post(route('request-center.counter.call', $r))->assertSessionHasNoErrors();
        $ticket = \App\Models\RequestCenter\Ticket::sole();
        $this->post(route('request-center.counter.act', [$ticket, 'recall']))->assertSessionHasNoErrors();
        $this->post(route('request-center.counter.act', [$ticket, 'done']))->assertSessionHasNoErrors();
        $this->assertSame('done', $ticket->fresh()->status);
        $this->get(route('request-center.counter.index', ['window' => $r->id]))->assertOk();
        $this->actingAs($this->staff('Faculty'))->get(route('request-center.counter.index'))->assertForbidden();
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

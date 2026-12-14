<?php

namespace Tests\Feature\RequestCenter;

use App\Models\RequestCenter\PaymentOrder;
use App\Models\RequestCenter\Window;
use App\Services\RequestCenter\ArtaReport;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SecondReviewTest extends TestCase
{
    use RefreshDatabase, MakesRequests;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('s3');
        Mail::fake();
    }

    /** Numeric limits share one counter per address with every other such route, biometric push included. */
    public function test_no_request_center_route_uses_a_shared_numeric_limit(): void
    {
        $numeric = collect(Route::getRoutes())->filter(fn ($r) => str_starts_with((string) $r->getName(), 'request-center.') || str_starts_with((string) $r->getName(), 'student-portal.requests.'))
            ->filter(fn ($r) => collect($r->gatherMiddleware())->contains(fn ($m) => is_string($m) && preg_match('/^throttle:\d/', $m)))
            ->map->getName()->values()->all();

        $this->assertSame([], $numeric);
    }

    public function test_on_time_is_judged_per_document_like_the_chart(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-07 09:00', 'Asia/Manila'));
        $request = $this->received(['GMC', 'TOR']);
        $short = $request->items->first(fn ($i) => $i->name !== 'Transcript of Records (Form 137)');
        $short->update(['due_date' => '2026-12-08']); // due before the other document

        Carbon::setTestNow(Carbon::parse('2026-12-10 09:00', 'Asia/Manila'));
        $this->complete($request, 'GMC', 'Guidance');
        $this->complete($request, 'GMC', 'Guidance');
        $this->complete($request, 'TOR', 'Registrar');
        $this->complete($request, 'TOR', 'Accountant');
        $this->complete($request, 'TOR', 'Cashier', ['or_number' => 'OR-1', 'amount_paid' => 150]);
        $this->complete($request, 'TOR', 'Registrar');
        $this->service()->release($request->fresh(), $this->staff('Records'), 'M', 'ID');

        $report = app(ArtaReport::class)->month(Carbon::parse('2026-12-01', 'Asia/Manila'));
        $this->assertSame([1, 0], [$report['released'], $report['on_time']]);
    }

    public function test_collections_count_money_on_the_receipt_date_and_as_paid(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-30 09:00', 'Asia/Manila'));
        $request = $this->received(['TOR']);
        $this->complete($request, 'TOR', 'Registrar');
        $this->complete($request, 'TOR', 'Accountant');
        Carbon::setTestNow(Carbon::parse('2026-12-01 09:00', 'Asia/Manila'));
        $this->complete($request, 'TOR', 'Cashier', ['or_number' => 'OR-9', 'amount_paid' => 140]);
        $this->assertSame(1, PaymentOrder::count());

        $get = fn (string $from, string $to) => $this->actingAs($this->staff('Cashier'))->get(route('request-center.collections.index', compact('from', 'to')));
        $get('2026-12-01', '2026-12-31')->assertInertia(fn ($p) => $p->where('total', 140)->where('rows.0.paid', 140));
        $get('2026-11-01', '2026-11-30')->assertInertia(fn ($p) => $p->where('total', 0)->has('rows', 0));
    }

    public function test_a_closed_window_takes_no_tickets_and_order_numbers_are_seeded(): void
    {
        $window = Window::where('prefix', 'R')->first();
        $window->update(['is_active' => false]);
        $this->actingAs($this->staff('Registrar'))->post(route('request-center.counter.issue'), ['window_id' => $window->id, 'priority' => false])
            ->assertSessionHasErrors('window_id');
        $this->assertDatabaseHas('rc_sequences', ['series' => 'O']);
    }
}

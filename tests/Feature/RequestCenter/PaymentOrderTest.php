<?php

namespace Tests\Feature\RequestCenter;

use App\Models\RequestCenter\DocumentType;
use App\Models\RequestCenter\PaymentOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PaymentOrderTest extends TestCase
{
    use RefreshDatabase, MakesRequests;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('s3');
        Mail::fake();
    }

    private function ordered(): array
    {
        [$request, $token] = $this->fileRequest(['TOR', 'GMC']);
        foreach ($request->attachments as $a) {
            $this->service()->verify($a, $this->staff('Registrar'));
        }
        $this->service()->receive($request, $this->staff('Registrar'));
        $this->complete($request->fresh(), 'TOR', 'Registrar');
        $this->complete($request->fresh(), 'TOR', 'Accountant');

        return [$request->fresh(), $token];
    }

    public function test_one_numbered_order_with_paid_documents_keeps_its_amount(): void
    {
        [$request] = $this->ordered();
        DocumentType::where('code', 'TOR')->update(['fee' => 999]);

        $order = PaymentOrder::sole();
        $this->assertMatchesRegularExpression('/^OP-\d{4}-\d{2}-001$/', $order->number);
        $this->assertSame([$request->id, '150.00', ['Transcript of Records (Form 137)']], [$order->request_id, $order->amount, array_column($order->lines, 'name')]);
    }

    public function test_the_order_is_a_pdf_for_the_holder_of_the_link_only(): void
    {
        [$request, $token] = $this->ordered();
        $this->get(route('request-center.public.order', $token))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->actingAs($this->staff('Cashier'))->get(route('request-center.queue.order', $request))->assertOk();

        [, $other] = $this->fileRequest(['GMC']);
        $this->get(route('request-center.public.order', $other))->assertNotFound();
    }

    public function test_collections_show_the_receipt_and_total_to_cashiers_only(): void
    {
        [$request] = $this->ordered();
        $step = $request->items()->whereHas('steps', fn ($q) => $q->where('status', 'current')->where('kind', 'payment'))->first()->currentStep();
        $this->service()->completeStep($step, $this->staff('Cashier'), ['or_number' => 'OR-77', 'amount_paid' => 150]);

        $this->actingAs($this->staff('Records'))->get(route('request-center.collections.index'))->assertForbidden();
        $this->actingAs($this->staff('Cashier'))->get(route('request-center.collections.index'))->assertOk()
            ->assertInertia(fn ($p) => $p->where('rows.0.or_number', 'OR-77')->where('rows.0.amount', 150)->where('total', 150));
        $this->get(route('request-center.collections.export'))->assertOk()->assertDownload();
    }
}

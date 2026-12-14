<?php

namespace Tests\Feature\RequestCenter;

use App\Models\RequestCenter\DocumentType;
use App\Models\RequestCenter\Setting;
use App\Services\RequestCenter\CatalogueService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ReviewFixesTest extends TestCase
{
    use RefreshDatabase, MakesRequests;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('s3');
        Mail::fake();
    }

    public function test_signed_out_visitors_get_the_public_route_names(): void
    {
        Setting::put('privacy_notice', 'x');
        Setting::put('public_enabled', '1');
        $this->get(route('request-center.public.create'))->assertOk()
            ->assertSee('request-center.public.find', false)->assertSee('request-center.display.data', false)
            ->assertDontSee('request-center.queue.index', false);
    }

    public function test_a_workflow_cannot_have_two_payments_or_pay_before_the_order(): void
    {
        $type = DocumentType::where('code', 'TOR')->first();
        $data = $type->only(['code', 'name', 'audiences', 'fee', 'fee_unit', 'arta_class', 'processing_days', 'requirements', 'is_active']);
        $step = fn (string $kind) => ['name' => $kind, 'kind' => $kind, 'role_name' => 'Registrar'];

        foreach ([['payment', 'payment', 'release'], ['order_of_payment', 'order_of_payment', 'release'], ['payment', 'order_of_payment', 'release']] as $kinds) {
            try {
                app(CatalogueService::class)->save($type, $data, array_map($step, $kinds), $this->staff('Registrar'));
                $this->fail('Accepted '.implode(', ', $kinds));
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('steps', $e->errors());
            }
        }
    }

    public function test_two_paid_documents_are_ordered_and_paid_once(): void
    {
        $request = $this->received(['TOR', 'F138']);
        foreach ($request->items as $item) {
            $this->service()->completeStep($item->currentStep(), $this->staff('Registrar'));
        }

        $first = fn () => $request->fresh()->items->first()->currentStep();
        $this->service()->completeStep($first(), $this->staff('Accountant'));
        $this->service()->completeStep($first(), $this->staff('Cashier'), ['or_number' => 'OR-1', 'amount_paid' => 200]);

        $this->assertSame(['prepare', 'prepare'], $request->fresh()->items->map(fn ($i) => $i->currentStep()->kind)->all());
    }

    public function test_resubmission_offers_every_requirement_and_refuses_unknown_files(): void
    {
        [$request, $token] = $this->fileRequest(['GMC'], ['requester_kind' => 'representative'], array_map($this->pdf(...), ['valid_id', 'requester_id', 'authorization_letter']));
        $this->service()->returnToRequester($request, $this->staff('Guidance'), 'Your ID is blurred');

        $this->get(route('request-center.public.track', $token))->assertInertia(fn ($p) => $p->where('request.requirements', fn ($r) => collect($r)->pluck('key')->sort()->values()->all() === ['authorization_letter', 'requester_id', 'valid_id']));
        try {
            $this->service()->resubmit($request->fresh(), [$this->pdf('clearance')]);
            $this->fail('Unknown file accepted');
        } catch (ValidationException) {
            $this->assertSame('returned', $request->fresh()->status);
        }
    }

    public function test_the_office_can_take_a_reply_for_a_walk_in_without_email(): void
    {
        [$request] = $this->service()->file(['series' => 'A', 'walk_in' => true, 'requester_name' => 'J', 'scholar_name' => 'J', 'purpose' => 'x'], [$this->typeId('GMC')], [], $this->staff('Registrar'));
        $this->service()->returnToRequester($request, $this->staff('Guidance'), 'Bring clearance');

        $this->actingAs($this->staff('Guidance'))->post(route('request-center.queue.resubmit', $request), [])->assertSessionHasNoErrors();
        $this->assertSame('submitted', $request->fresh()->status);
    }

    public function test_a_payment_pause_over_a_weekend_gives_back_working_days_only(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-17 09:00', 'Asia/Manila')); // Thursday
        $request = $this->received(['TOR']);
        $due = $request->items->first()->due_date;
        $this->complete($request, 'TOR', 'Registrar');

        Carbon::setTestNow(Carbon::parse('2026-12-21 09:00', 'Asia/Manila')); // Monday
        $this->complete($request->fresh(), 'TOR', 'Accountant');
        $this->complete($request->fresh(), 'TOR', 'Cashier', ['or_number' => 'OR-2', 'amount_paid' => 150]);

        $this->assertSame(app(\App\Services\RequestCenter\WorkingDays::class)->add($due, 2)->toDateString(), $request->fresh()->items->first()->due_date->toDateString());
    }
}

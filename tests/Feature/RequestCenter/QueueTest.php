<?php

namespace Tests\Feature\RequestCenter;

use App\Models\RequestCenter\RecordRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class QueueTest extends TestCase
{
    use RefreshDatabase, MakesRequests;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('s3');
        Mail::fake();
    }

    public function test_needs_my_action_shows_only_my_steps(): void
    {
        $this->received(['TOR']);
        $count = fn (string $role) => count($this->actingAs($this->staff($role))->get(route('request-center.queue.index'))->assertOk()->viewData('page')['props']['rows']['data']);

        $this->assertSame(1, $count('Registrar'));
        $this->assertSame(0, $count('Cashier'));
    }

    public function test_attachment_needs_permission_and_release_works_over_http(): void
    {
        $request = $this->received(['GMC']);
        $attachment = $request->attachments->first();
        $this->actingAs($this->staff('Faculty'))->get(route('request-center.queue.attachment', $attachment))->assertForbidden();
        $this->actingAs($this->staff('Guidance'))->get(route('request-center.queue.attachment', $attachment))->assertOk();

        $step = fn () => $request->items()->first()->currentStep();
        $this->post(route('request-center.queue.step', $step()))->assertSessionHasNoErrors();
        $this->post(route('request-center.queue.step', $step()))->assertSessionHasNoErrors();
        $this->actingAs($this->staff('Records'))->post(route('request-center.queue.release', $request), ['claimed_by_name' => '', 'id_presented' => ''])
            ->assertSessionHasErrors(['claimed_by_name', 'id_presented']);
        $this->post(route('request-center.queue.release', $request), ['claimed_by_name' => 'Maria Santos', 'id_presented' => 'Passport']);
        $this->assertSame('released', $request->fresh()->status);
    }

    public function test_walk_in_needs_no_code_or_email_or_files(): void
    {
        $this->actingAs($this->staff('Registrar'))->post(route('request-center.queue.walk-in'), [
            'series' => 'A', 'scholar_name' => 'Juan Cruz', 'purpose' => 'Employment', 'documents' => [$this->typeId('TOR')],
        ])->assertSessionHasNoErrors();

        $request = RecordRequest::firstOrFail();
        $this->assertSame(['Juan Cruz', null, 'submitted'], [$request->requester_name, $request->email, $request->status]);
    }

    public function test_timeline_does_not_show_payment_done_before_it_is_paid(): void
    {
        $request = $this->received(['TOR']);
        $this->complete($request, 'TOR', 'Registrar');

        $states = collect(app(\App\Services\RequestCenter\RequestPresenter::class)->forRequester($request->fresh())['timeline'])->pluck('state', 'label');
        $this->assertSame(['done', 'now', 'next'], [$states['Received'], $states['Payment'], $states['Under Processing']]);
    }
}

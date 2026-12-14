<?php

namespace Tests\Feature\RequestCenter;

use App\Mail\RequestCenter\CodeMail;
use App\Models\RequestCenter\RecordRequest;
use App\Models\RequestCenter\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PublicFlowTest extends TestCase
{
    use RefreshDatabase, MakesRequests;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('s3');
        Mail::fake();
    }

    private function enable(): void
    {
        Setting::put('privacy_notice', 'We keep your data.');
        Setting::put('public_enabled', '1');
    }

    private function code(string $email): string
    {
        $this->post(route('request-center.public.code'), ['email' => $email]);
        $code = null;
        Mail::assertSent(CodeMail::class, function (CodeMail $m) use (&$code) {
            $code = $m->code;

            return true;
        });

        return $code;
    }

    private function payload(string $code): array
    {
        return [
            'series' => 'A', 'requester_kind' => 'self', 'requester_name' => 'Maria Santos', 'scholar_name' => 'Maria Santos', 'batch_year' => 2021,
            'email' => 'maria@example.com', 'purpose' => 'Scholarship', 'documents' => [$this->typeId('GMC')],
            'attachments' => [$this->pdf('valid_id')], 'consent' => true, 'code' => $code,
        ];
    }

    public function test_form_is_404_until_enabled(): void
    {
        $this->get(route('request-center.public.create'))->assertNotFound();
        $this->post(route('request-center.public.store'), [])->assertNotFound();
        $this->enable();
        $this->get(route('request-center.public.create'))->assertOk();
    }

    public function test_submit_files_an_A_request_and_the_link_tracks_it(): void
    {
        $this->enable();
        $response = $this->post(route('request-center.public.store'), $this->payload($this->code('maria@example.com')));
        $response->assertSessionHasNoErrors();

        $request = RecordRequest::firstOrFail();
        $this->assertStringStartsWith('A-', $request->number);
        $this->assertNotNull($request->privacy_consent_at);
        $this->assertStringContainsString('/requests/track/', $response->headers->get('Location'));
        $this->get($response->headers->get('Location'))->assertOk()->assertInertia(fn ($p) => $p->component('RequestCenter/Public/Track')->where('request.number', $request->number)->missing('request.attachments'));
    }

    public function test_wrong_code_five_times_locks_the_code_and_honeypot_is_refused(): void
    {
        $this->enable();
        $code = $this->code('maria@example.com');
        $wrong = $code === '000000' ? '111111' : '000000';
        foreach (range(1, 5) as $i) {
            $this->post(route('request-center.public.store'), $this->payload($wrong))->assertSessionHasErrors('code');
        }
        $this->post(route('request-center.public.store'), $this->payload($code))->assertSessionHasErrors('code');
        $this->post(route('request-center.public.store'), ['website' => 'x'] + $this->payload($code))->assertSessionHasErrors('website');
        $this->assertDatabaseCount('rc_requests', 0);
    }

    public function test_find_answers_the_same_for_unknown_email_and_unknown_token_is_404(): void
    {
        $this->fileRequest(['GMC']);
        $known = $this->post(route('request-center.public.find.send'), ['email' => 'maria@example.com']);
        $unknown = $this->post(route('request-center.public.find.send'), ['email' => 'nobody@example.com']);
        $this->assertSame([$known->getStatusCode(), session('success')], [$unknown->getStatusCode(), session('success')]);
        $this->get('/requests/track/'.str_repeat('a', 48))->assertNotFound();
    }

    public function test_asking_for_links_again_does_not_break_the_links_already_sent(): void
    {
        [, $token] = $this->fileRequest(['GMC']);
        $this->post(route('request-center.public.find.send'), ['email' => 'maria@example.com']);

        $this->get(route('request-center.public.track', $token))->assertOk();
        Mail::assertSent(\App\Mail\RequestCenter\LinksMail::class, fn ($m) => str_ends_with($m->links[0]['url'], $token));
    }

    public function test_the_office_can_withdraw_a_leaked_link_and_send_a_new_one(): void
    {
        [$request, $old] = $this->fileRequest(['GMC']);
        $this->actingAs($this->staff('Faculty'))->post(route('request-center.queue.new-link', $request))->assertForbidden();
        $this->actingAs($this->staff('Guidance'))->post(route('request-center.queue.new-link', $request))->assertSessionHasNoErrors();

        $this->get(route('request-center.public.track', $old))->assertNotFound();
        Mail::assertSent(\App\Mail\RequestCenter\LinksMail::class, function ($m) use ($old) {
            return ! str_ends_with($m->links[0]['url'], $old) && $this->get($m->links[0]['url'])->isOk();
        });
    }
}

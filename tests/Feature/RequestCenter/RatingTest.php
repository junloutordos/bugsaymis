<?php

namespace Tests\Feature\RequestCenter;

use App\Mail\RequestCenter\StatusMail;
use App\Models\CsmResponse;
use App\Models\RequestCenter\Line;
use App\Models\RequestCenter\RecordRequest;
use App\Models\RequestCenter\Ticket;
use App\Models\RequestCenter\Window;
use App\Services\RequestCenter\ArtaReport;
use App\Services\RequestCenter\Qr;
use App\Services\RequestCenter\QueueDesk;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/** Asking for the CSM rating: by email, at the window, on the queue phone and once again later. */
class RatingTest extends TestCase
{
    use RefreshDatabase, MakesRequests;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-14 09:00', 'Asia/Manila'));
        Storage::fake('s3');
        Mail::fake();
    }

    private function answers(): array
    {
        return array_fill_keys(array_map(fn ($i) => "sqd{$i}", range(0, 8)), 4)
            + ['client_type' => 'citizen', 'region_of_residence' => 'Caraga', 'cc1' => 1, 'cc2' => 1, 'cc3' => 1];
    }

    /** @return array{0:RecordRequest,1:string} */
    private function released(array $data = []): array
    {
        [$request, $token] = $this->fileRequest(['GMC'], $data);
        foreach ($request->attachments as $a) {
            $this->service()->verify($a, $this->staff('Guidance'));
        }
        $this->service()->receive($request, $this->staff('Guidance'));
        $this->complete($request->fresh(), 'GMC', 'Guidance');
        $this->complete($request->fresh(), 'GMC', 'Guidance');
        $this->service()->release($request->fresh(), $this->staff('Records'), 'Maria', 'ID');

        return [$request->fresh(), $token];
    }

    private function served(?RecordRequest $request = null): Ticket
    {
        $line = Line::firstOrFail();
        $line->update(['is_open' => true]);
        $window = Window::where('line_id', $line->id)->firstOrFail();
        $window->update(['role_name' => 'Guidance']);
        $desk = app(QueueDesk::class);
        $ticket = $desk->issue($line, false, $request, 'phone');
        $desk->callNext($window->fresh(), $this->staff('Guidance'));

        return $ticket->fresh();
    }

    private function done(Ticket $ticket): Ticket
    {
        app(QueueDesk::class)->finish($ticket, $this->staff('Guidance'));

        return $ticket->fresh();
    }

    public function test_the_release_email_opens_the_survey_directly(): void
    {
        [, $token] = $this->released();

        Mail::assertSent(StatusMail::class, fn (StatusMail $m) => $m->event === 'released'
            && $m->surveyUrl === route('request-center.public.survey', $token)
            && str_contains($m->render(), e($m->surveyUrl)));
    }

    public function test_at_the_window_a_signed_link_opens_only_the_survey(): void
    {
        [$request] = $this->released();
        // The same link the code holds (the clock is frozen). Staff get the picture only, not a link to click.
        $url = url(URL::temporarySignedRoute('request-center.public.rate', now()->addDay(), $request, false));
        $this->actingAs($this->staff('Guidance'))->get(route('request-center.queue.show', $request))
            ->assertInertia(fn ($p) => $p->where('selected.survey_qr', Qr::dataUri($url))->missing('selected.survey_url'));
        auth()->logout();

        $this->get(strtok($url, '?'))->assertForbidden();
        $submit = null;
        $this->get($url)->assertOk()->assertInertia(function ($p) use (&$submit) {
            $p->component('RequestCenter/Public/Survey')->where('backUrl', null)->where('submitUrl', function ($v) use (&$submit) {
                $submit = $v;

                return true;
            });
        });
        $this->post($submit, $this->answers())->assertSessionHasNoErrors();
        $this->assertSame(['alumni_credentials'], CsmResponse::sole()->service_availed);

        $this->actingAs($this->staff('Guidance'))->get(route('request-center.queue.show', $request))
            ->assertInertia(fn ($p) => $p->where('selected.survey_qr', null));
    }

    public function test_a_finished_queue_visit_can_be_rated_once(): void
    {
        $ticket = $this->served();
        $url = route('request-center.line.survey.store', $ticket->token);
        $this->post($url, $this->answers())->assertStatus(409);
        $this->getJson(route('request-center.line.data', $ticket->token))->assertJsonPath('can_rate', false);

        $ticket = $this->done($ticket);
        $this->getJson(route('request-center.line.data', $ticket->token))->assertJsonPath('can_rate', true);
        $this->get(route('request-center.line.survey', $ticket->token))->assertOk()
            ->assertInertia(fn ($p) => $p->where('subject', "Visit {$ticket->code}"));
        $this->post($url, $this->answers())->assertSessionHasNoErrors();
        $this->post($url, $this->answers())->assertSessionHasNoErrors();

        $csm = CsmResponse::sole();
        $this->assertSame([Ticket::class, $ticket->id, $ticket->line->name, ['office_transaction']], [$csm->respondable_type, $csm->respondable_id, $csm->office_availed, $csm->service_availed]);
        $this->getJson(route('request-center.line.data', $ticket->token))->assertJsonPath('can_rate', false)->assertJsonPath('rated', true);
    }

    public function test_a_visit_that_claimed_a_document_asks_only_once(): void
    {
        [$request, $token] = $this->released();
        $ticket = $this->done($this->served($request));

        $this->post(route('request-center.line.survey.store', $ticket->token), $this->answers())->assertSessionHasNoErrors();
        $this->assertSame(RecordRequest::class, CsmResponse::sole()->respondable_type);
        $this->post(route('request-center.public.survey.store', $token), $this->answers())->assertSessionHasNoErrors();
        $this->assertDatabaseCount('csm_responses', 1);
    }

    public function test_one_reminder_goes_out_after_three_days(): void
    {
        [$quiet] = $this->released();
        [$answered, $token] = $this->released();
        $this->post(route('request-center.public.survey.store', $token), $this->answers());
        $reminders = fn () => Mail::sent(StatusMail::class, fn (StatusMail $m) => $m->event === 'survey');

        Carbon::setTestNow(now()->addDays(2));
        $this->artisan('rc:survey-reminders')->assertSuccessful();
        $this->assertCount(0, $reminders());

        Carbon::setTestNow(now()->addDays(2));
        $this->artisan('rc:survey-reminders')->assertSuccessful();
        $this->artisan('rc:survey-reminders')->assertSuccessful();
        $this->assertSame([$quiet->number], $reminders()->map(fn (StatusMail $m) => $m->record->number)->values()->all());
    }

    public function test_an_old_release_is_not_reminded(): void
    {
        $this->released();
        Carbon::setTestNow(now()->addDays(30));
        $this->artisan('rc:survey-reminders')->assertSuccessful();

        Mail::assertNotSent(StatusMail::class, fn (StatusMail $m) => $m->event === 'survey');
    }

    public function test_visit_ratings_are_reported_apart_from_document_ratings(): void
    {
        $ticket = $this->done($this->served());
        $this->post(route('request-center.line.survey.store', $ticket->token), $this->answers());

        $report = app(ArtaReport::class)->month(now());
        $this->assertSame([0, null, 1, 4.0], [$report['answered'], $report['satisfaction'], $report['visits']['answered'], $report['visits']['satisfaction']]);
    }
}

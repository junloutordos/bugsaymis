<?php

namespace Tests\Feature\RequestCenter;

use App\Mail\RequestCenter\StatusMail;
use App\Models\CsmResponse;
use App\Models\RequestCenter\Line;
use App\Models\RequestCenter\RecordRequest;
use App\Models\RequestCenter\Ticket;
use App\Models\RequestCenter\Window;
use App\Models\Role;
use App\Models\User;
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

    private function ready(): RecordRequest
    {
        [$request] = $this->fileRequest(['GMC']);
        foreach ($request->attachments as $a) {
            $this->service()->verify($a, $this->staff('Guidance'));
        }
        $this->service()->receive($request, $this->staff('Guidance'));
        $this->complete($request->fresh(), 'GMC', 'Guidance');
        $this->complete($request->fresh(), 'GMC', 'Guidance');

        return $request->fresh();
    }

    /** Releases documents and also operates the test window (Guidance). */
    private function releaser(): User
    {
        $user = $this->staff('Records');
        $user->roles()->syncWithoutDetaching(Role::where('name', 'Guidance')->value('id'));

        return $user->fresh();
    }

    private function releaseWith(RecordRequest $request, ?Ticket $ticket)
    {
        return $this->actingAs($this->releaser())->post(route('request-center.queue.release', $request), [
            'claimed_by_name' => 'Maria', 'id_presented' => 'ID', 'ticket_id' => $ticket?->id,
        ]);
    }

    public function test_releasing_offers_the_claimants_queue_number_and_links_it(): void
    {
        $request = $this->ready();
        $ticket = $this->served();
        $this->actingAs($this->releaser())->get(route('request-center.queue.show', $request))
            ->assertInertia(fn ($p) => $p->where('selected.release_tickets.0.code', $ticket->code)->where('selected.release_ticket_id', $ticket->id));
        $this->releaseWith($request, $ticket)->assertSessionHasNoErrors();
        $this->assertSame($request->id, $ticket->fresh()->request_id);

        $ticket = $this->done($ticket);
        auth()->logout();
        $this->post(route('request-center.line.survey.store', $ticket->token), $this->answers())->assertSessionHasNoErrors();
        $this->assertSame([RecordRequest::class, $request->id], [CsmResponse::sole()->respondable_type, CsmResponse::sole()->respondable_id]);
    }

    public function test_a_number_from_someone_elses_window_cannot_be_linked(): void
    {
        $request = $this->ready();
        $ticket = $this->served(); // at a Guidance window, which Records alone does not operate
        $records = $this->staff('Records');

        $this->actingAs($records)->get(route('request-center.queue.show', $request))
            ->assertInertia(fn ($p) => $p->where('selected.release_tickets', []));
        $this->actingAs($records)->post(route('request-center.queue.release', $request), ['claimed_by_name' => 'Maria', 'id_presented' => 'ID', 'ticket_id' => $ticket->id])
            ->assertSessionHasErrors('ticket_id');
        $this->assertNull($ticket->fresh()->request_id);
    }

    public function test_an_answer_sent_from_the_ticket_is_not_signed_with_the_requesters_account(): void
    {
        [$request] = $this->released();
        $request->update(['user_id' => $this->staff('Records')->id]);
        $ticket = $this->done($this->served($request));
        auth()->logout();
        $this->post(route('request-center.line.survey.store', $ticket->token), $this->answers())->assertSessionHasNoErrors();

        $this->assertNull(CsmResponse::sole()->user_id);
    }

    public function test_a_visit_rated_before_the_release_is_not_asked_again(): void
    {
        $request = $this->ready();
        $ticket = $this->done($this->served());
        $this->post(route('request-center.line.survey.store', $ticket->token), $this->answers());
        $this->releaseWith($request, $ticket)->assertSessionHasNoErrors();

        Mail::assertSent(StatusMail::class, fn (StatusMail $m) => $m->event === 'released' && $m->surveyUrl === null);
        $this->actingAs($this->staff('Guidance'))->get(route('request-center.queue.show', $request))
            ->assertInertia(fn ($p) => $p->where('selected.survey_qr', null));
        Carbon::setTestNow(now()->addDays(4));
        $this->artisan('rc:survey-reminders')->assertSuccessful();
        Mail::assertNotSent(StatusMail::class, fn (StatusMail $m) => $m->event === 'survey');
        $this->assertDatabaseCount('csm_responses', 1);
    }

    public function test_rating_an_earlier_filing_visit_does_not_stand_for_the_document(): void
    {
        $request = $this->ready();
        $ticket = $this->done($this->served($request));
        $this->post(route('request-center.line.survey.store', $ticket->token), $this->answers());
        Carbon::setTestNow(now()->addDays(3));
        $this->releaseWith($request, null)->assertSessionHasNoErrors();

        Mail::assertSent(StatusMail::class, fn (StatusMail $m) => $m->event === 'released' && $m->surveyUrl !== null);
    }

    public function test_only_a_number_from_today_and_free_to_link_is_accepted(): void
    {
        $request = $this->ready();
        $old = $this->done($this->served());
        Carbon::setTestNow(now()->addDay());

        $this->releaseWith($request, $old)->assertSessionHasErrors('ticket_id');
        $this->assertSame('ready', $request->fresh()->status);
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

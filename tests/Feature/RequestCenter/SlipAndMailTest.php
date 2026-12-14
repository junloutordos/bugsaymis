<?php

namespace Tests\Feature\RequestCenter;

use App\Mail\RequestCenter\StatusMail;
use App\Services\RequestCenter\RequestSlipPdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SlipAndMailTest extends TestCase
{
    use RefreshDatabase, MakesRequests;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('s3');
        Mail::fake();
    }

    private function sent(string $event): int
    {
        return Mail::sent(StatusMail::class, fn (StatusMail $m) => $m->event === $event)->count();
    }

    public function test_slip_is_a_pdf_served_to_the_holder_of_the_link(): void
    {
        [$request, $token] = $this->fileRequest(['GMC']);
        $this->assertStringStartsWith('%PDF', app(RequestSlipPdf::class)->render($request));
        $this->assertStringContainsString($request->number, app(RequestSlipPdf::class)->html($request));
        $this->get(route('request-center.public.slip', $token))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get(route('request-center.public.slip', str_repeat('b', 48)))->assertNotFound();
    }

    public function test_requester_is_mailed_at_each_change_and_staff_are_told_once(): void
    {
        $this->staff('Records');
        [$request] = $this->fileRequest(['GMC']);
        $this->assertSame(1, $this->sent('submitted'));

        $guidance = $this->staff('Guidance');
        $this->service()->verify($request->attachments->first(), $guidance);
        $this->service()->verify($request->attachments->last(), $guidance);
        $this->service()->receive($request, $guidance);
        $this->service()->returnToRequester($request->fresh(), $guidance, 'Blurred');
        $this->service()->resubmit($request->fresh(), []);
        $this->complete($request->fresh(), 'GMC', 'Guidance');
        $this->complete($request->fresh(), 'GMC', 'Guidance');
        $this->assertSame([1, 1], [$this->sent('returned'), $this->sent('ready')]);

        $this->service()->release($request->fresh(), $this->staff('Records'), 'Maria', 'ID');
        $this->assertSame(1, $this->sent('released'));
        $this->assertSame(1, DB::table('notifications')->where('notifiable_id', $this->staff('Records')->id)->count());
    }

    public function test_no_mail_to_a_walk_in_without_email(): void
    {
        $this->service()->file(['series' => 'A', 'walk_in' => true, 'requester_name' => 'J', 'scholar_name' => 'J', 'purpose' => 'x'], [$this->typeId('GMC')], [], $this->staff('Registrar'));
        Mail::assertNothingSent();
    }
}

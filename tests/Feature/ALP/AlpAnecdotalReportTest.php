<?php

namespace Tests\Feature\ALP;

use App\Mail\AlpAnecdotalParentMail;
use App\Models\ALP\AlpAnecdotalReport;
use App\Models\ALP\AlpMembership;
use App\Services\ALP\AlpAnecdotalService;
use App\Services\ApprovalInboxService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\ALP\Concerns\MakesAlpSigners;
use Tests\Support\AssumesSignatureImage;
use Tests\TestCase;

/** SWR-2026-0067: PSHS-00-F-CID-16, signed by the adviser, then the parent by secure link, then noted by the CID Chief. */
class AlpAnecdotalReportTest extends TestCase
{
    use MakesAlpSigners, RefreshDatabase, AssumesSignatureImage;

    private AlpMembership $member;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->makeClub('accredited');
        $this->member = $this->member('Cruz', 'active', ['birthday' => '2012-03-04', 'memailaddress' => 'mom@example.com', 'femailaddress' => 'dad@example.com']);
    }

    private function store(array $extra = [], $user = null)
    {
        return $this->actingAs($user ?? $this->adviser)->post(route('alp.anecdotals.store', $this->cycle), $extra + [
            'alp_membership_id' => $this->member->id, 'quarter' => '1st Quarter', 'narrative' => 'Helped a new member.', 'pin' => '123456', 'send' => true,
        ]);
    }

    private function report(): AlpAnecdotalReport
    {
        return AlpAnecdotalReport::latest('id')->firstOrFail();
    }

    private function token(): string
    {
        $url = null;
        Mail::assertSent(AlpAnecdotalParentMail::class, function ($mail) use (&$url) {
            $url = $mail->url;

            return true;
        });

        return basename($url);
    }

    private function verify(string $token, string $birthday = '2012-03-04')
    {
        return $this->post(route('alp.anecdotal.parent.verify', $token), ['birthday' => $birthday]);
    }

    public function test_only_the_adviser_writes_it_and_sending_emails_both_parents(): void
    {
        $this->store([], $this->coordinator)->assertForbidden();
        $this->store()->assertSessionHasNoErrors();

        $this->assertSame('awaiting_parent', $this->report()->status);
        Mail::assertSent(AlpAnecdotalParentMail::class, 2);
        $this->assertNotSame($this->token(), $this->report()->token_hash); // only the hash is stored
    }

    public function test_a_draft_sends_nothing(): void
    {
        $this->store(['send' => false, 'pin' => null])->assertSessionHasNoErrors();
        $this->assertSame('draft', $this->report()->status);
        Mail::assertNothingSent();
    }

    public function test_it_cannot_be_sent_without_a_parent_email_or_birthday(): void
    {
        \DB::table('students')->where('id', $this->member->student_id)->update(['memailaddress' => '', 'femailaddress' => '']);
        $this->store()->assertSessionHasErrors('send');
        $this->assertSame(0, AlpAnecdotalReport::where('status', 'awaiting_parent')->count());
    }

    public function test_the_parent_must_pass_the_birthday_check_before_reading_or_signing(): void
    {
        $this->store();
        $token = $this->token();
        $sign = fn () => $this->post(route('alp.anecdotal.parent.sign', $token), ['name' => 'Maria Cruz', 'relationship' => 'Mother', 'confirm' => true]);

        $this->get(route('alp.anecdotal.parent.show', $token))->assertOk()->assertDontSee('Helped a new member.');
        $sign();
        $this->assertSame('awaiting_parent', $this->report()->status);

        $this->verify($token, '2012-01-01')->assertSessionHasErrors('birthday');
        $this->verify($token)->assertRedirect();
        $this->get(route('alp.anecdotal.parent.show', $token))->assertSee('Helped a new member.');
        $sign();

        $this->assertSame('awaiting_cid', $this->report()->status);
        $this->assertSame('Maria Cruz', $this->report()->parent_name);
    }

    public function test_five_wrong_birthdays_lock_the_link(): void
    {
        $this->store();
        $token = $this->token();
        foreach (range(1, 5) as $i) {
            $this->verify($token, '2000-01-01');
        }
        $this->verify($token);
        $this->post(route('alp.anecdotal.parent.sign', $token), ['name' => 'Maria Cruz', 'relationship' => 'Mother', 'confirm' => true]);
        $this->assertSame('awaiting_parent', $this->report()->status);
    }

    public function test_the_cid_chief_notes_it_with_remarks_from_the_inbox(): void
    {
        $this->store();
        $items = fn () => collect((new ApprovalInboxService($this->cidChief, personal: true))->getPendingItems())->firstWhere('type', 'alp_anecdotals')['items'] ?? [];
        $this->assertCount(0, $items());

        $token = $this->token();
        $this->verify($token);
        $this->post(route('alp.anecdotal.parent.sign', $token), ['name' => 'Maria Cruz', 'relationship' => 'Mother', 'confirm' => true]);
        $this->assertCount(1, $items());

        $this->actingAs($this->cidChief)->post(route('approvals.approve', ['type' => 'alp_anecdotals', 'id' => $this->report()->id]), ['pin' => '123456', 'remarks' => 'Commendable.']);
        $this->assertSame('noted', $this->report()->status);

        $html = app(AlpAnecdotalService::class)->html($this->report());
        foreach (['ANECDOTAL REPORT', 'Helped a new member.', 'Maria Cruz', 'Commendable.', 'PSHS-00-F-CID-16-Ver02-Rev0'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
    }

    public function test_a_sent_report_cannot_be_edited_until_withdrawn_which_kills_the_link(): void
    {
        $this->store();
        $token = $this->token();
        $this->store(['id' => $this->report()->id, 'narrative' => 'Changed'])->assertStatus(422);

        $this->actingAs($this->adviser)->post(route('alp.anecdotals.withdraw', [$this->cycle, $this->report()]))->assertRedirect();
        $this->assertSame('draft', $this->report()->status);
        $this->verify($token);
        $this->post(route('alp.anecdotal.parent.sign', $token), ['name' => 'Maria Cruz', 'relationship' => 'Mother', 'confirm' => true]);
        $this->assertSame('draft', $this->report()->status);
    }
}

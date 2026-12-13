<?php

namespace Tests\Feature\ALP;

use App\Models\ALP\AlpCertificate;
use App\Services\ALP\AlpCertificateService;
use App\Services\ApprovalInboxService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\ALP\Concerns\MakesAlpSigners;
use Tests\Support\AssumesSignatureImage;
use Tests\TestCase;

/** SWR-2026-0062: adviser issues, coordinator then CID Chief approve, only then can a certificate be downloaded. */
class AlpCertificateTest extends TestCase
{
    use MakesAlpSigners, RefreshDatabase, AssumesSignatureImage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeClub('closed');
        $this->member('Cruz', 'completed');
        $this->member('Dizon', 'completed');
        $this->member('Gone', 'removed');
    }

    private function sign($user)
    {
        return $this->actingAs($user)->post(route('alp.certificates.sign', $this->cycle), ['pin' => '123456']);
    }

    private function statuses(): array
    {
        return AlpCertificate::orderBy('id')->pluck('status')->all();
    }

    public function test_completed_members_get_numbered_certificates_approved_in_order(): void
    {
        $this->sign($this->coordinator)->assertForbidden();
        $this->sign($this->adviser)->assertRedirect();

        $this->assertSame(['pending_coordinator', 'pending_coordinator'], $this->statuses());
        $this->assertSame(['ALP-2026-2027-CHESS-0001', 'ALP-2026-2027-CHESS-0002'], AlpCertificate::orderBy('id')->pluck('certificate_no')->all());

        $this->sign($this->cidChief)->assertForbidden();
        $this->sign($this->coordinator)->assertRedirect();
        $this->assertSame(['pending_cid', 'pending_cid'], $this->statuses());
        $this->sign($this->cidChief)->assertRedirect();
        $this->assertSame(['approved', 'approved'], $this->statuses());
        $this->assertNotNull(AlpCertificate::first()->given_on);
    }

    public function test_certificates_wait_for_year_end_closing(): void
    {
        $this->cycle->update(['status' => 'accredited']);
        $this->sign($this->adviser)->assertStatus(422);
        $this->assertSame(0, AlpCertificate::count());
    }

    public function test_nothing_downloads_before_the_cid_chief_approves(): void
    {
        $this->sign($this->adviser);
        $membership = AlpCertificate::first()->membership;
        $url = route('alp.members.certificate', [$this->cycle, $membership]);

        $this->actingAs($this->adviser)->get($url)->assertStatus(422);
        $this->sign($this->coordinator);
        $this->sign($this->cidChief);
        $this->actingAs($this->adviser)->get($url)->assertOk()->assertHeader('content-type', 'application/pdf');
    }

    public function test_the_printed_certificate_follows_the_template(): void
    {
        $this->sign($this->adviser);
        $html = app(AlpCertificateService::class)->html(AlpCertificate::first());

        foreach (['CERTIFICATE OF COMPLETION', 'CRUZ', 'Chess Club', 'School Year 2026-2027', 'BOT Resolution No. 2025-06-163', 'ALP-2026-2027-CHESS-0001', 'Chief, Curriculum and Instruction Division'] as $text) {
            $this->assertStringContainsStringIgnoringCase($text, $html);
        }
    }

    public function test_a_returned_batch_keeps_its_numbers_when_issued_again(): void
    {
        $this->sign($this->adviser);
        app(AlpCertificateService::class)->returnBatch($this->cycle, $this->coordinator, 'Fix the names');
        $this->assertSame(['returned', 'returned'], $this->statuses());

        $this->sign($this->adviser)->assertRedirect();
        $this->assertSame(['pending_coordinator', 'pending_coordinator'], $this->statuses());
        $this->assertSame(2, AlpCertificate::count());
        $this->assertSame('ALP-2026-2027-CHESS-0001', AlpCertificate::orderBy('id')->first()->certificate_no);
    }

    public function test_the_inbox_shows_one_batch_to_the_next_approver_only(): void
    {
        $this->sign($this->adviser);
        $items = fn ($user) => collect((new ApprovalInboxService($user, personal: true))->getPendingItems())->firstWhere('type', 'alp_certificates')['items'] ?? [];

        $this->assertCount(1, $items($this->coordinator));
        $this->assertCount(0, $items($this->cidChief));
        $this->actingAs($this->coordinator)->post(route('approvals.approve', ['type' => 'alp_certificates', 'id' => $this->cycle->id]), ['pin' => '123456']);
        $this->assertCount(1, $items($this->cidChief));
    }

    public function test_a_student_downloads_only_their_own_approved_certificate(): void
    {
        $this->sign($this->adviser);
        $mine = AlpCertificate::orderBy('id')->first();
        $student = $mine->membership->student;
        $student->forceFill(['pisaysystemID' => 'PS-1'])->save();
        $other = AlpCertificate::orderByDesc('id')->first();
        $this->withSession(['student_pisaysystemID' => 'PS-1', 'student_name' => 'Cruz, Ana']);

        $this->get(route('student-portal.alp.certificate', $mine))->assertNotFound();
        $this->sign($this->coordinator);
        $this->sign($this->cidChief);
        $this->withSession(['student_pisaysystemID' => 'PS-1', 'student_name' => 'Cruz, Ana']);
        $this->get(route('student-portal.alp.certificate', $mine))->assertOk();
        $this->get(route('student-portal.alp.certificate', $other))->assertNotFound();
    }
}

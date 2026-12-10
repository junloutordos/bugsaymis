<?php

namespace Tests\Feature;

use App\Mail\AppVersionReleaseMail;
use App\Models\AppVersion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class AppVersionReleaseMailTest extends TestCase
{
    use RefreshDatabase;

    private function makeVersion(): AppVersion
    {
        return AppVersion::create([
            'version' => '9.9.999',
            'date' => '2026-09-29',
            'remarks' => 'Redesigned the sign-in experience and shipped Registrar analytics.',
            'changes' => [
                'features' => ['Premium split-screen sign-in page.', 'Registrar map overlay.'],
                'fixes' => ['Fixed city-matching accuracy.'],
                'improvements' => [],
            ],
            'is_current' => true,
            'is_visible' => true,
        ]);
    }

    public function test_it_is_queued_onto_the_bulk_queue(): void
    {
        $mail = new AppVersionReleaseMail($this->makeVersion(), User::factory()->create());

        $this->assertContains(\Illuminate\Contracts\Queue\ShouldQueue::class, class_implements($mail));
        $this->assertEquals('bulk', $mail->queue);
    }

    public function test_subject_includes_the_version_number(): void
    {
        $mail = new AppVersionReleaseMail($this->makeVersion(), User::factory()->create());

        $built = $mail->build();

        $this->assertEquals('What\'s New in Atlas v9.9.999', $built->subject);
    }

    public function test_rendered_body_includes_greeting_remarks_and_every_change_item(): void
    {
        $user = User::factory()->create(['name' => 'Jane Dela Cruz']);
        $mail = new AppVersionReleaseMail($this->makeVersion(), $user);

        $html = $mail->render();

        $this->assertStringContainsString('Jane Dela Cruz', $html);
        $this->assertStringContainsString('Redesigned the sign-in experience', $html);
        $this->assertStringContainsString('Premium split-screen sign-in page.', $html);
        $this->assertStringContainsString('Registrar map overlay.', $html);
        $this->assertStringContainsString('Fixed city-matching accuracy.', $html);
        $this->assertStringContainsString('v9.9.999', $html);
        // Logo regression guard (Task 1) — this real Mailable also exercises the shared layout.
        $this->assertStringNotContainsString('https://mis.crc.pshs.edu.ph/images/atlas-logo-full.png', $html);
    }

    public function test_a_group_with_no_items_is_not_rendered(): void
    {
        $mail = new AppVersionReleaseMail($this->makeVersion(), User::factory()->create());

        $html = $mail->render();

        $this->assertStringNotContainsString('Improvements', $html);
    }

    public function test_a_release_with_a_preview_block_renders_the_preview_callout_in_the_email(): void
    {
        $version = $this->makeVersion();
        $version->update(['changes' => array_merge($version->changes, ['preview' => [
            'label' => 'Preview',
            'title' => 'Meeting Recorder & Minutes',
            'note' => 'This module is in pilot testing.',
            'details' => ['Record from the REC button.', 'Audio is kept 90 days after approval.'],
        ]])]);

        $html = (new AppVersionReleaseMail($version->fresh(), User::factory()->create()))->render();

        $this->assertStringContainsString('Preview', $html);
        $this->assertStringContainsString('Meeting Recorder &amp; Minutes', $html);   // escaped
        $this->assertStringContainsString('This module is in pilot testing.', $html);
        $this->assertStringContainsString('Record from the REC button.', $html);
        $this->assertStringContainsString('Audio is kept 90 days after approval.', $html);
    }

    public function test_preview_text_is_escaped_in_the_email(): void
    {
        $version = $this->makeVersion();
        $version->update(['changes' => array_merge($version->changes, ['preview' => [
            'label' => 'Preview', 'title' => '<script>x</script>', 'note' => 'n', 'details' => [],
        ]])]);

        $html = (new AppVersionReleaseMail($version->fresh(), User::factory()->create()))->render();

        $this->assertStringNotContainsString('<script>x</script>', $html);
    }

    public function test_a_release_without_a_preview_block_renders_no_preview_callout(): void
    {
        $html = (new AppVersionReleaseMail($this->makeVersion(), User::factory()->create()))->render();

        $this->assertStringNotContainsString('pilot testing', strtolower($html));
        $this->assertStringNotContainsString('class="preview-callout"', $html); // the CSS rule name is in every email; the element is not
    }

    private function slides(int $n = 2): array
    {
        $out = [];
        for ($i = 1; $i <= $n; $i++) {
            $out[] = ['type' => 'image', 'title' => "Slide title $i", 'body' => "Slide body $i",
                'image' => "whats-new/9.9.999/s$i.webp", 'alt' => "Alt text $i"];
        }

        return $out;
    }

    public function test_email_renders_hero_and_cards_with_alt_text_and_absolute_image_urls(): void
    {
        $version = $this->makeVersion();
        $version->update(['highlights' => $this->slides(3)]);

        $html = (new AppVersionReleaseMail($version->fresh(), User::factory()->create()))->render();

        foreach ([1, 2, 3] as $i) {
            $this->assertStringContainsString("Slide title $i", $html);
            $this->assertStringContainsString("Slide body $i", $html);
            $this->assertStringContainsString('alt="Alt text '.$i.'"', $html);
            $this->assertStringContainsString(asset("whats-new/9.9.999/s$i.webp"), $html);
        }
        $this->assertStringContainsString('Open in Atlas', $html);
        $this->assertStringContainsString('Also in this release', $html);
        $this->assertStringContainsString('Registrar map overlay.', $html);   // bullets kept
    }

    public function test_email_shows_the_hero_plus_at_most_three_cards(): void
    {
        $version = $this->makeVersion();
        $version->update(['highlights' => $this->slides(5)]);

        $html = (new AppVersionReleaseMail($version->fresh(), User::factory()->create()))->render();

        $this->assertStringContainsString('Slide title 4', $html);
        $this->assertStringNotContainsString('Slide title 5', $html);
    }

    public function test_email_omits_slides_the_recipient_cannot_see(): void
    {
        $slides = $this->slides(2);
        $slides[1]['permission'] = 'hr.leave.approve';
        $version = $this->makeVersion();
        $version->update(['highlights' => $slides]);

        $html = (new AppVersionReleaseMail($version->fresh(), User::factory()->create()))->render();

        $this->assertStringContainsString('Slide title 1', $html);
        $this->assertStringNotContainsString('Slide title 2', $html);
    }

    public function test_email_escapes_slide_text(): void
    {
        $slides = $this->slides(1);
        $slides[0]['title'] = '<script>x</script>';
        $version = $this->makeVersion();
        $version->update(['highlights' => $slides]);

        $html = (new AppVersionReleaseMail($version->fresh(), User::factory()->create()))->render();

        $this->assertStringNotContainsString('<script>x</script>', $html);
    }

    public function test_email_without_highlights_is_unchanged(): void
    {
        $html = (new AppVersionReleaseMail($this->makeVersion(), User::factory()->create()))->render();

        $this->assertStringContainsString('See Full Changelog', $html);
        $this->assertStringNotContainsString('Open in Atlas', $html);
        $this->assertStringNotContainsString('Also in this release', $html);
        $this->assertStringContainsString('Registrar map overlay.', $html);
    }

    public function test_email_falls_back_when_every_slide_is_filtered_out(): void
    {
        $slides = $this->slides(1);
        $slides[0]['permission'] = 'hr.leave.approve';
        $version = $this->makeVersion();
        $version->update(['highlights' => $slides]);

        $html = (new AppVersionReleaseMail($version->fresh(), User::factory()->create()))->render();

        $this->assertStringContainsString('See Full Changelog', $html);
        $this->assertStringNotContainsString('Slide title 1', $html);
    }

    public function test_sent_email_carries_screenshots_inline_instead_of_linking_to_them(): void
    {
        // Mail apps fetch remote images from abroad, which the site's firewall refuses.
        config(['mail.default' => 'array']);
        $version = $this->makeVersion();
        $version->update(['highlights' => [
            ['type' => 'image', 'title' => 'Check a PDF', 'image' => 'whats-new/2.233.410/check-a-pdf.webp', 'alt' => 'Shot'],
        ]]);

        Mail::to('someone@example.com')->sendNow(new AppVersionReleaseMail($version->fresh(), User::factory()->create()));

        $email = Mail::mailer('array')->getSymfonyTransport()->messages()->first()->getOriginalMessage();
        $html = $email->getHtmlBody();

        $this->assertStringNotContainsString('whats-new/', preg_replace('/cid:[^"]+/', '', $html));
        $this->assertMatchesRegularExpression('/<img src="cid:[^"]+" alt="Shot"/', $html);

        $jpeg = file_get_contents(public_path('whats-new/2.233.410/check-a-pdf.jpg'));
        $inline = collect($email->getAttachments())->filter(fn ($part) => $part->getBody() === $jpeg);
        $this->assertCount(1, $inline);
        $this->assertSame('inline', $inline->first()->getDisposition());
    }
}

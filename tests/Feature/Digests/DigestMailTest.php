<?php

namespace Tests\Feature\Digests;

use App\Mail\DigestMail;
use App\Models\Digest\DigestDelivery;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class DigestMailTest extends TestCase
{
    use RefreshDatabase;

    private function content(array $overrides = []): array
    {
        return array_merge([
            'subject' => 'Your weekly digest · 30 Nov – 6 Dec 2026 · 3 waiting for your action',
            'period_label' => '30 Nov – 6 Dec 2026',
            'type_name' => 'Weekly roundup',
            'cadence' => 'weekly',
            'kpis' => [['label' => 'Waiting for you', 'value' => '3'], ['label' => 'Announcements', 'value' => '1']],
            'editors_note' => 'A busy week ahead, thank you all.',
            'blocks' => [
                ['key' => 'approvals', 'label' => 'Waiting for your action', 'view' => 'emails.digest.blocks.approvals',
                    'data' => ['count' => 3, 'items' => [['title' => 'Leave applications', 'meta' => '2 waiting · 1 overdue', 'url' => 'https://x.test/inbox']], 'cta_url' => 'https://x.test/inbox']],
                ['key' => 'announcements', 'label' => 'Announcements', 'view' => 'emails.digest.blocks.announcements',
                    'data' => ['count' => 1, 'items' => [['title' => 'Flag ceremony moved', 'meta' => '2 Dec', 'url' => 'https://x.test/a/1']], 'cta_url' => 'https://x.test/a']],
            ],
        ], $overrides);
    }

    private function mail(array $content = null): DigestMail
    {
        $user = new User(['name' => 'Maria Santos', 'email' => 'maria@example.test']);

        return new DigestMail($user, new DigestDelivery(), $content ?? $this->content(), 'https://x.test/unsub/1', 'https://x.test/view/1');
    }

    public function test_renders_blocks_and_kpis(): void
    {
        $mail = $this->mail();

        $mail->assertHasSubject('Your weekly digest · 30 Nov – 6 Dec 2026 · 3 waiting for your action');
        $mail->assertSeeInHtml('Weekly roundup');
        $mail->assertSeeInHtml('30 Nov – 6 Dec 2026');
        $mail->assertSeeInHtml('Maria');
        $mail->assertSeeInHtml('Waiting for your action');
        $mail->assertSeeInHtml('Leave applications');
        $mail->assertSeeInHtml('2 waiting · 1 overdue');
        $mail->assertSeeInHtml('Flag ceremony moved');
        $mail->assertSeeInHtml('A busy week ahead, thank you all.');
        $mail->assertSeeInHtml('https://x.test/inbox');
    }

    public function test_contains_unsubscribe_and_browser_links_and_list_unsubscribe_header(): void
    {
        $mail = $this->mail();
        $mail->assertSeeInHtml('https://x.test/unsub/1');
        $mail->assertSeeInHtml('https://x.test/view/1');
        $mail->assertSeeInHtml(route('profile.notifications'));

        config(['mail.default' => 'array']);
        Mail::to('maria@example.test')->send($mail);
        $sent = Mail::mailer('array')->getSymfonyTransport()->messages()->last()->getOriginalMessage();

        $this->assertSame('<https://x.test/unsub/1>', $sent->getHeaders()->get('List-Unsubscribe')->getBodyAsString());
        $this->assertSame('List-Unsubscribe=One-Click', $sent->getHeaders()->get('List-Unsubscribe-Post')->getBodyAsString());
    }

    public function test_plain_text_part_exists(): void
    {
        config(['mail.default' => 'array']);
        Mail::to('maria@example.test')->send($this->mail());
        $sent = Mail::mailer('array')->getSymfonyTransport()->messages()->last()->getOriginalMessage();

        $this->assertStringContainsString('Leave applications', $sent->getTextBody());
        $this->assertStringContainsString('https://x.test/unsub/1', $sent->getTextBody());
    }

    public function test_no_forbidden_content_only_whitelisted_fields_are_printed(): void
    {
        $content = $this->content();
        $content['blocks'][0]['data']['reason'] = 'MEDICAL SECRET';
        $content['blocks'][0]['data']['items'][0]['salary'] = 'PHP 99,999';
        $content['blocks'][] = ['key' => 'hr_snapshot', 'label' => 'Your leave and DTR', 'view' => 'emails.digest.blocks.hr_snapshot',
            'data' => ['leave_balance_note' => 'Vacation Leave: 13 days', 'dtr_status' => 'Approved · 16 Nov – 30 Nov 2026', 'cta_url' => 'https://x.test/leave', 'reason' => 'MEDICAL SECRET']];

        $html = $this->mail($content)->render();

        $this->assertStringContainsString('Vacation Leave: 13 days', $html);
        $this->assertStringNotContainsString('MEDICAL SECRET', $html);
        $this->assertStringNotContainsString('99,999', $html);
    }

    public function test_campus_snapshot_and_rollup_render(): void
    {
        $content = $this->content(['blocks' => [['key' => 'campus_snapshot', 'label' => 'Campus snapshot', 'view' => 'emails.digest.blocks.campus_snapshot',
            'data' => ['kpis' => [['label' => 'Staff headcount', 'value' => '155']], 'cta_url' => 'https://x.test/d', 'rollup' => ['filed' => 12, 'previous' => 8]]]]]);

        $html = $this->mail($content)->render();

        $this->assertStringContainsString('Staff headcount', $html);
        $this->assertStringContainsString('155', $html);
        $this->assertStringContainsString('12 requests filed', $html);
        $this->assertStringContainsString('up 4 from the previous period', $html);
    }

    public function test_group_headings_and_the_today_split_are_printed_in_both_parts(): void
    {
        $content = $this->content(['lead' => 'Here is what needs you today.', 'blocks' => [
            ['key' => 'calendar', 'label' => 'Your calendar', 'view' => 'emails.digest.blocks.calendar', 'group' => 'Looking ahead',
                'data' => ['count' => 1, 'items' => [], 'cta_url' => 'https://x.test/d', 'groups' => [
                    ['label' => 'Today', 'items' => [['title' => 'Faculty meeting', 'meta' => 'Mon 7 Dec', 'url' => 'https://x.test/m']]],
                ]]],
        ]]);
        config(['mail.default' => 'array']);
        Mail::to('maria@example.test')->send($this->mail($content));
        $sent = Mail::mailer('array')->getSymfonyTransport()->messages()->last()->getOriginalMessage();

        foreach ([$sent->getHtmlBody(), $sent->getTextBody()] as $body) {
            $this->assertStringContainsString('Here is what needs you today.', $body);
            $this->assertStringContainsString('Looking ahead', $body);
            $this->assertStringContainsString('Today', $body);
            $this->assertStringContainsString('Faculty meeting', $body);
        }
    }
}

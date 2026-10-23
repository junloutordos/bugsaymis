<?php

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class StorageProxyAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('s3');
    }

    public function test_guest_is_redirected(): void
    {
        Storage::disk('s3')->put('profile_pictures/a.png', 'x');

        $this->get('/media/profile_pictures/a.png')->assertRedirect();
    }

    public function test_allowlisted_prefixes_are_served(): void
    {
        $user = User::factory()->create();
        foreach (['profile_pictures/a.png', 'signatures/b.png', 'rewards/gantimpala/signatures/c.png', 'announcements/d.jpg'] as $key) {
            Storage::disk('s3')->put($key, 'x');
            $this->actingAs($user)->get('/media/' . $key)->assertOk();
        }
    }

    public function test_other_prefixes_are_not_served_even_when_the_object_exists(): void
    {
        $user = User::factory()->create();
        foreach (['payroll/archive/x.json', 'payroll/uploads/2026/10/x.csv', 'wfh/photos/p.jpg', 'medical/m.pdf', 'signatures/../payroll/x.json'] as $key) {
            Storage::disk('s3')->put($key, 'secret');
            $this->actingAs($user)->get('/media/' . $key)->assertNotFound();
        }
    }

    public function test_chat_attachment_is_limited_to_conversation_participants(): void
    {
        [$sender, $recipient, $outsider] = User::factory()->count(3)->create();
        $key = 'chat/attachments/1/file.png';
        Storage::disk('s3')->put($key, 'x');

        $conv = Conversation::create(['type' => 'direct', 'created_by' => $sender->id]);
        $conv->participants()->attach([$sender->id, $recipient->id]);
        Message::create(['conversation_id' => $conv->id, 'sender_id' => $sender->id, 'body' => '', 'attachment_path' => $key]);

        $this->actingAs($recipient)->get('/media/' . $key)->assertOk();
        $this->actingAs($outsider)->get('/media/' . $key)->assertNotFound();
    }

    public function test_orphan_chat_path_with_no_message_is_not_served(): void
    {
        $user = User::factory()->create();
        Storage::disk('s3')->put('chat/attachments/9/orphan.png', 'x');

        $this->actingAs($user)->get('/media/chat/attachments/9/orphan.png')->assertNotFound();
    }
}

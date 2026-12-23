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
        foreach (['profile_pictures/a.png', 'announcements/d.jpg'] as $key) {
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

    public function test_a_signature_image_is_served_only_to_its_owner(): void
    {
        [$owner, $other] = User::factory()->count(2)->create();
        $current = "signatures/user_{$owner->id}_200.png";
        $previous = "signatures/user_{$owner->id}_100.png";
        $owner->forceFill(['electronic_signature' => $current])->save();
        foreach ([$current, $previous, 'signatures/divisions/division_1_1.png'] as $key) {
            Storage::disk('s3')->put($key, 'x');
        }

        $this->actingAs($owner)->get('/media/'.$current)->assertOk();
        $this->actingAs($owner)->get('/media/'.$previous)->assertOk();
        $this->actingAs($other)->get('/media/'.$current)->assertNotFound();
        $this->actingAs($other)->get('/media/'.$previous)->assertNotFound();
        $this->actingAs($other)->get('/media/signatures/divisions/division_1_1.png')->assertNotFound();
    }

    public function test_nomination_signatures_need_the_nomination_permission(): void
    {
        Storage::disk('s3')->put('rewards/gantimpala/signatures/c.png', 'x');
        $viewer = User::factory()->create();
        $role = \App\Models\Role::create(['name' => 'Gantimpala '.uniqid()]);
        $role->permissions()->attach(\App\Models\Permission::firstOrCreate(['name' => 'rewards.gantimpala.view'], ['module' => 'Rewards', 'description' => 'x']));
        $viewer->roles()->attach($role);

        $this->actingAs($viewer)->get('/media/rewards/gantimpala/signatures/c.png')->assertOk();
        $this->actingAs(User::factory()->create())->get('/media/rewards/gantimpala/signatures/c.png')->assertNotFound();
    }
}

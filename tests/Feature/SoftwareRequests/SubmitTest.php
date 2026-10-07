<?php

namespace Tests\Feature\SoftwareRequests;

use App\Jobs\SoftwareRequests\TriageSoftwareRequestJob;
use App\Models\SoftwareRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SubmitTest extends TestCase
{
    use RefreshDatabase;

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    private function payload(array $over = []): array
    {
        return array_merge([
            'type'        => 'new_module',
            'title'       => 'Visitor logbook',
            'description' => 'We need a digital visitor logbook for the guard house with ID capture.',
            'urgency'     => 'normal',
            'attachments' => [[
                'kind' => 'flowchart', 'name' => 'flow.png', 'data_uri' => 'data:image/png;base64,' . self::PNG,
            ]],
        ], $over);
    }

    private function employee(): User
    {
        return User::factory()->create(['account_type' => 'employee']);
    }

    public function test_employee_submits_request_with_flowchart_and_triage_is_queued(): void
    {
        Storage::fake('s3');
        Queue::fake();
        $user = $this->employee();

        $res = $this->actingAs($user)->postJson(route('software-requests.store'), $this->payload());

        $res->assertOk()->assertJsonPath('request_no', 'SWR-' . now()->format('Y') . '-0001');
        $r = SoftwareRequest::firstOrFail();
        $this->assertSame($user->id, $r->user_id);
        $this->assertSame('submitted', $r->status);
        $this->assertCount(1, $r->attachments);
        Storage::disk('s3')->assertExists($r->attachments->first()->s3_key);
        $this->assertSame('submitted', $r->events->first()->type);
        Queue::assertPushed(TriageSoftwareRequestJob::class, fn ($j) => $j->requestId === $r->id);
    }

    public function test_attachment_with_spoofed_mime_is_rejected_and_nothing_is_stored(): void
    {
        Storage::fake('s3');
        Queue::fake();

        $res = $this->actingAs($this->employee())->postJson(route('software-requests.store'), $this->payload([
            'attachments' => [['kind' => 'document', 'name' => 'x.png', 'data_uri' => 'data:image/png;base64,' . base64_encode('MZ not an image')]],
        ]));

        $res->assertStatus(422);
        $this->assertSame(0, SoftwareRequest::count());
        Storage::disk('s3')->assertDirectoryEmpty('/');
    }

    public function test_attachment_over_4mb_is_rejected(): void
    {
        Storage::fake('s3');
        Queue::fake();
        $big = base64_encode(base64_decode(self::PNG) . str_repeat("\0", 5 * 1024 * 1024));

        $this->actingAs($this->employee())->postJson(route('software-requests.store'), $this->payload([
            'attachments' => [['kind' => 'flowchart', 'name' => 'big.png', 'data_uri' => 'data:image/png;base64,' . $big]],
        ]))->assertStatus(422);

        $this->assertSame(0, SoftwareRequest::count());
    }

    public function test_only_owner_can_view_a_request(): void
    {
        Storage::fake('s3');
        Queue::fake();
        $owner = $this->employee();
        $this->actingAs($owner)->postJson(route('software-requests.store'), $this->payload())->assertOk();
        $r = SoftwareRequest::firstOrFail();

        $this->actingAs($this->employee())->get(route('software-requests.show', $r))->assertForbidden();
        $this->actingAs($owner)->get(route('software-requests.show', $r))->assertOk();
    }

    public function test_student_account_cannot_submit(): void
    {
        Queue::fake();
        $student = User::factory()->create(['account_type' => 'student']);

        $this->actingAs($student)->postJson(route('software-requests.store'), $this->payload())->assertForbidden();
    }

    public function test_total_attachment_size_is_capped_below_the_server_body_limit(): void
    {
        Storage::fake('s3');
        Queue::fake();
        $file = fn ($n) => ['kind' => 'document', 'name' => "p{$n}.png", 'data_uri' => 'data:image/png;base64,' . base64_encode(base64_decode(self::PNG) . str_repeat("\0", (int) (3.8 * 1024 * 1024)))];

        $this->actingAs($this->employee())->postJson(route('software-requests.store'), $this->payload([
            'attachments' => [$file(1), $file(2), $file(3), $file(4)],
        ]))->assertStatus(422)->assertJsonValidationErrors('attachments');

        $this->assertSame(0, SoftwareRequest::count());
    }
}

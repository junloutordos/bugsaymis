<?php

namespace Tests\Feature\SignedPdf;

use App\Models\DigitalSignature;
use App\Models\ITJobRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** trySign used to swallow every PIN problem, so a wrong PIN on the completion step silently skipped the signature. */
class ItjrCompletionSigningTest extends TestCase
{
    use RefreshDatabase;

    private function requester(): array
    {
        Storage::fake('s3');
        Storage::disk('s3')->put('signatures/t.png', 'png');
        $u = User::factory()->create();
        $u->forceFill(['signature_pin' => Hash::make('123456'), 'electronic_signature' => 'signatures/t.png'])->save();
        $itjr = ITJobRequest::create([
            'itjr_no' => '20261209-0002', 'user_id' => $u->id, 'category' => 'Hardware', 'title' => 'Mouse', 'description' => 'Broken',
            'status' => 'Acted by MIS', 'divisionchief_id' => $u->id, 'assignedto' => null,
        ]);

        return [$u, $itjr];
    }

    public function test_a_wrong_pin_is_refused_and_the_request_is_not_completed(): void
    {
        [$u, $itjr] = $this->requester();

        $this->actingAs($u)->post(route('jobrequests.confirm', $itjr), ['rating' => 5, 'remarks' => null, 'pin' => '000000'])->assertSessionHasErrors('pin');

        $this->assertSame('Acted by MIS', $itjr->fresh()->status);
        $this->assertSame(0, DigitalSignature::count());
    }

    public function test_completing_without_a_pin_still_works_unsigned(): void
    {
        [$u, $itjr] = $this->requester();

        $this->actingAs($u)->post(route('jobrequests.confirm', $itjr), ['rating' => 5, 'remarks' => null])->assertSessionHasNoErrors();

        $this->assertSame('Request Completed', $itjr->fresh()->status);
        $this->assertSame(0, DigitalSignature::count());
    }

    public function test_a_correct_pin_signs_the_completion(): void
    {
        [$u, $itjr] = $this->requester();

        $this->actingAs($u)->post(route('jobrequests.confirm', $itjr), ['rating' => 5, 'remarks' => null, 'pin' => '123456'])->assertSessionHasNoErrors();

        $this->assertSame('Request Completed', $itjr->fresh()->status);
        $this->assertSame(1, DigitalSignature::where('signable_id', $itjr->id)->count());
    }
}

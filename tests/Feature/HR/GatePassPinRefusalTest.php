<?php

namespace Tests\Feature\HR;

use App\Models\Division;
use App\Models\GatePass;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** A refused signature PIN must reach the person filing: nothing is saved and they are told why. */
class GatePassPinRefusalTest extends TestCase
{
    use RefreshDatabase;

    private function staff(): User
    {
        $chief = User::factory()->create(['email' => 'chief'.uniqid().'@crc.pshs.edu.ph']);
        $division = Division::create(['division_name' => 'Div '.uniqid(), 'acronym' => 'TD', 'division_chief_id' => $chief->id, 'status' => 'active']);
        $staff = User::factory()->create([
            'badge_id' => (string) random_int(100000, 999999),
            'division_id' => $division->id,
            'signature_pin' => '123456',
        ]);
        // Filing also needs a saved signature picture.
        Storage::fake('s3');
        $path = "signatures/user_{$staff->id}.png";
        Storage::disk('s3')->put($path, 'png');
        $staff->forceFill(['electronic_signature' => $path])->save();
        RateLimiter::clear('signature-pin:'.$staff->id);

        return $staff;
    }

    private function payload(string $pin): array
    {
        return [
            'gatepass_type'    => 'Official Business',
            'gatepass_date'    => now()->addDay()->toDateString(),
            'gatepass_timeout' => '08:00',
            'gatepass_timein'  => '12:00',
            'destination'      => 'DepEd Caraga',
            'purpose'          => 'Submit report',
            'pin'              => $pin,
        ];
    }

    public function test_a_wrong_pin_is_refused_and_nothing_is_filed(): void
    {
        Mail::fake();
        $staff = $this->staff();

        $this->actingAs($staff)->postJson(route('gatepass.store'), $this->payload('000000'))
            ->assertUnprocessable()
            ->assertJsonPath('errors.pin.0', 'The digital signature PIN is incorrect.');

        $this->assertSame(0, GatePass::count());
    }

    public function test_after_five_wrong_pins_the_message_says_to_wait_not_that_the_pin_is_wrong(): void
    {
        Mail::fake();
        $this->freezeTime();
        $staff = $this->staff();

        for ($i = 0; $i < 5; $i++) {
            $this->actingAs($staff)->postJson(route('gatepass.store'), $this->payload('000000'))
                ->assertJsonPath('errors.pin.0', 'The digital signature PIN is incorrect.');
        }

        $this->actingAs($staff)->postJson(route('gatepass.store'), $this->payload('123456'))
            ->assertUnprocessable()
            ->assertJsonPath('errors.pin.0', 'Too many PIN attempts. Try again in 15 minutes.');

        $this->assertSame(0, GatePass::count());

        $this->travel(16)->minutes();

        $this->actingAs($staff)->postJson(route('gatepass.store'), $this->payload('123456'))->assertCreated();
    }

    /**
     * Without `Accept: application/json` Laravel answers a refusal with a redirect, which fetch() follows to a
     * 200 page: the form closed as if saved. Every writing request on the page has to send it.
     */
    public function test_every_write_request_on_the_gate_pass_page_asks_for_json(): void
    {
        $page = file_get_contents(resource_path('js/Pages/HumanResource/GatePass/Index.vue'));
        preg_match_all('/await fetch\(.*?\n\s*\}\)/s', $page, $calls);

        $this->assertNotEmpty($calls[0]);
        foreach ($calls[0] as $call) {
            $this->assertMatchesRegularExpression("/'Accept': 'application\/json'|headers: jsonHeaders\(\)/", $call, $call);
        }
    }
}

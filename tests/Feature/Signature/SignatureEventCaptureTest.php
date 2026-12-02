<?php

namespace Tests\Feature\Signature;

use App\Models\SignatureEvent;
use App\Models\User;
use App\Services\DigitalSignatureService;
use App\Services\Signature\SignatureEventRecorder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class SignatureEventCaptureTest extends TestCase
{
    use RefreshDatabase;

    private function signer(?string $pin = '123456'): User
    {
        $u = User::factory()->create();
        $u->forceFill(['signature_pin' => $pin ? Hash::make($pin) : null])->save();

        return $u;
    }

    /** A signing action as a real request: PIN gate, then $docs signature records. */
    private function act(User $u, string $pin, int $docs, string $name = 'demo.sign', int $status = 200): void
    {
        Route::post('/_t/'.$name, function () use ($pin, $docs, $status) {
            $s = app(DigitalSignatureService::class);
            $s->assertSigningPin(request()->user(), $pin);
            for ($i = 1; $i <= $docs; $i++) {
                $s->sign(request()->user(), 'App\\Models\\HR\\LeaveApplication', $i, "Leave {$i}", 'x');
            }

            return response('ok', $status);
        })->middleware('web')->name($name);
        Route::getRoutes()->refreshNameLookups();

        $this->actingAs($u)->withHeader('User-Agent', 'TestAgent/1')->postJson('/_t/'.$name);
    }

    public function test_pin_sign_records_method_ip_agent_and_document(): void
    {
        $u = $this->signer();
        $this->act($u, '123456', 1);

        $e = SignatureEvent::sole();
        $this->assertSame([$u->id, 'pin', 'Leave 1', 'Leave Application', 'TestAgent/1', 'demo.sign'], [$e->user_id, $e->method, $e->document_title, $e->module, $e->user_agent, $e->route_name]);
        $this->assertNotNull($e->ip_address);
        $this->assertNotNull($e->digital_signature_id);
    }

    public function test_bulk_sign_records_a_row_per_document_and_no_extra(): void
    {
        $this->act($this->signer(), '123456', 5);
        $this->assertSame(5, SignatureEvent::where('method', 'pin')->count());
        $this->assertSame(5, SignatureEvent::count());
    }

    public function test_pin_gate_without_a_signature_record_appears_once(): void
    {
        $this->act($this->signer(), '123456', 0, 'residence-hall.referrals.sign');

        $e = SignatureEvent::sole();
        $this->assertNull($e->digital_signature_id);
        $this->assertSame('Residence Hall', $e->module);
    }

    public function test_wrong_pin_or_a_failed_action_records_nothing(): void
    {
        $this->act($this->signer(), '000000', 0, 'demo.wrong');
        $this->act($this->signer(), '123456', 0, 'demo.refused', 409);
        $this->assertSame(0, SignatureEvent::count());
    }

    public function test_testing_the_pin_on_the_profile_records_nothing(): void
    {
        $this->act($this->signer(), '123456', 0, 'profile.signature.demo');
        $this->assertSame(0, SignatureEvent::count());
    }

    public function test_signer_without_a_pin_is_method_none(): void
    {
        $u = $this->signer(null);
        app(DigitalSignatureService::class)->sign($u, 'App\\Models\\GatePass', 1, 'GP', 'x');
        $this->assertSame('none', SignatureEvent::sole()->method);
    }

    public function test_a_logging_failure_does_not_break_signing(): void
    {
        $this->app->scoped(SignatureEventRecorder::class, fn () => new class extends SignatureEventRecorder
        {
            protected function write(array $row): void
            {
                throw new \RuntimeException('disk full');
            }
        });

        $sig = app(DigitalSignatureService::class)->sign($this->signer(), 'App\\Models\\GatePass', 1, 'GP', 'x');
        $this->assertDatabaseHas('digital_signatures', ['id' => $sig->id]);
    }
}

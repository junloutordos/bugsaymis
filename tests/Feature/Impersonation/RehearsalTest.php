<?php

namespace Tests\Feature\Impersonation;

use App\Models\AuditLog;
use App\Models\DigitalSignature;
use App\Models\Role;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\DigitalSignatureService;
use Database\Seeders\ImpersonationPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class RehearsalTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Support\AssumesSignatureImage;

    private User $admin;
    private User $target;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ImpersonationPermissionSeeder::class);

        $this->admin = User::factory()->create();
        $this->admin->roles()->attach(Role::firstOrCreate(['name' => 'Administrator'])->id);
        $this->target = User::factory()->create();
        $this->target->roles()->attach(Role::firstOrCreate(['name' => 'Staff'])->id);

        Route::middleware(['web', 'auth'])->group(function () {
            // Mimics an approval: a state change, then PIN check (if any), then signing.
            Route::post('/_imp/sign', function (Request $request) {
                DB::table('audit_logs')->insert(['action' => 'state-change-marker', 'created_at' => now(), 'updated_at' => now()]);
                dispatch(function () {});
                $svc = app(DigitalSignatureService::class);
                $user = $request->user();
                $svc->assertSigningPin($user, $request->input('pin'));
                $svc->sign($user, 'test', 1, 'Test doc', 'content');

                return response()->json(['ok' => true]);
            })->name('imp.sign');

            Route::post('/_imp/sign-boom', function (Request $request) {
                DB::table('audit_logs')->insert(['action' => 'state-change-marker', 'created_at' => now(), 'updated_at' => now()]);
                app(DigitalSignatureService::class)->assertSigningPin($request->user(), $request->input('pin'));
                app(DigitalSignatureService::class)->sign($request->user(), 'test', 1, 'Test doc', 'content');
                throw new \RuntimeException('PDF stamping failed');
            })->name('imp.sign-boom');

            // A flow that uses assertSigningPin() (IPCR finalize, ALP, ...) and stamps a signature image with no
            // DigitalSignature record: a signer with no PIN never reaches verifyPin(), so the gate must catch it.
            Route::match(['GET', 'POST'], '/_imp/assert-pin', function (Request $request) {
                DB::table('audit_logs')->insert(['action' => 'state-change-marker', 'created_at' => now(), 'updated_at' => now()]);
                app(DigitalSignatureService::class)->assertSigningPin($request->user(), $request->input('pin'));

                return response()->json(['ok' => true]);
            })->name('imp.assert-pin');

            Route::post('/_imp/note', function () {
                AuditLogger::log(['action' => 'edit', 'new_values' => ['note' => 'plain write']]);

                return response()->json(['ok' => true]);
            })->name('imp.note');
        });

        config(['queue.default' => 'database']);

        // Rehearsal builds a sandbox beside the real `s3` disk; tests have no AWS config, so give it a local one.
        config(['filesystems.disks.s3' => ['driver' => 'local', 'root' => storage_path('framework/testing/disks/s3')]]);
        Storage::fake('s3');
    }

    private function startAs(User $target): void
    {
        $this->actingAs($this->admin)
            ->postJson(route('impersonate.start'), ['user_id' => $target->id, 'reason' => 'ERR-0199 repro'])->assertOk();
    }

    private function markerCount(): int
    {
        return AuditLog::where('action', 'state-change-marker')->count();
    }

    public function test_signing_with_a_pin_is_rehearsed_and_nothing_is_saved(): void
    {
        app(DigitalSignatureService::class)->setPin($this->target, '123456');
        $this->startAs($this->target);

        $this->postJson('/_imp/sign', ['pin' => 'anything-at-all'])
            ->assertOk()->assertJsonPath('ok', true)->assertHeader('X-Impersonation-Rehearsal', '1');

        $this->assertSame(0, DigitalSignature::count());
        $this->assertSame(0, $this->markerCount(), 'state changes roll back too');
        $this->assertSame(0, DB::table('jobs')->count(), 'queued work rolls back too');
        $this->assertTrue(AuditLog::where('action', 'impersonation.rehearsal')->where('impersonator_id', $this->admin->id)->exists());
    }

    public function test_the_pin_field_may_be_left_empty_in_rehearsal(): void
    {
        app(DigitalSignatureService::class)->setPin($this->target, '123456');
        $this->startAs($this->target);

        $this->postJson('/_imp/sign')->assertOk()->assertHeader('X-Impersonation-Rehearsal', '1');
        $this->assertSame(0, DigitalSignature::count());
    }

    public function test_the_targets_real_pin_lockout_is_never_touched(): void
    {
        app(DigitalSignatureService::class)->setPin($this->target, '123456');
        $this->startAs($this->target);

        for ($i = 0; $i < 8; $i++) {
            $this->postJson('/_imp/sign', ['pin' => 'x'])->assertOk();
        }

        $this->assertSame(0, RateLimiter::attempts('signature-pin:'.$this->target->id));
    }

    public function test_a_target_with_no_pin_is_still_rehearsed(): void
    {
        $this->startAs($this->target);

        $this->postJson('/_imp/sign')->assertOk()->assertHeader('X-Impersonation-Rehearsal', '1');

        $this->assertSame(0, DigitalSignature::count());
        $this->assertSame(0, $this->markerCount());
    }

    public function test_an_exception_during_rehearsal_still_rolls_back_and_returns_the_real_error(): void
    {
        $this->startAs($this->target);

        $this->postJson('/_imp/sign-boom')->assertStatus(500);

        $this->assertSame(0, DigitalSignature::count());
        $this->assertSame(0, $this->markerCount());
    }

    public function test_a_plain_write_while_impersonating_is_committed_and_stamped(): void
    {
        $this->startAs($this->target);

        $this->postJson('/_imp/note')->assertOk()->assertHeaderMissing('X-Impersonation-Rehearsal');

        $log = AuditLog::where('action', 'edit')->where('new_values->note', 'plain write')->firstOrFail();
        $this->assertSame($this->target->id, (int) $log->user_id);
        $this->assertSame($this->admin->id, (int) $log->impersonator_id);
    }

    public function test_get_requests_are_wrapped_too_because_some_get_routes_change_state(): void
    {
        $this->startAs($this->target);
        $level = DB::transactionLevel();

        Route::middleware(['web', 'auth'])->get('/_imp/level', fn () => response()->json(['level' => DB::transactionLevel()]));

        $this->getJson('/_imp/level')->assertJsonPath('level', $level + 1);
    }

    public function test_assert_signing_pin_flows_are_rehearsed_even_when_the_signer_has_no_pin(): void
    {
        $this->startAs($this->target);

        $this->postJson('/_imp/assert-pin')->assertOk()->assertHeader('X-Impersonation-Rehearsal', '1');

        $this->assertSame(0, $this->markerCount());
    }

    public function test_signing_outside_the_rollback_scope_fails_closed(): void
    {
        // Called directly, with no rollback scope open (as if a path escaped EnforceImpersonation).
        $request = Request::create('/');
        $request->setLaravelSession($this->app['session.store']);
        $request->setUserResolver(fn () => \Illuminate\Support\Facades\Auth::user());
        $this->app->instance('request', $request);
        \Illuminate\Support\Facades\Auth::login($this->admin);
        app(\App\Services\Impersonation\ImpersonationService::class)->start($this->admin, $this->target, 'ERR-0199 repro', $request);
        $svc = app(DigitalSignatureService::class);

        // PIN check: no bypass without the scope.
        $svc->setPin($this->target, '123456');
        $this->assertFalse($svc->verifyPin($this->target, '000000'));

        // assertSigningPin refuses.
        try {
            $svc->assertSigningPin($this->target, '000000');
            $this->fail('expected a ValidationException');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('pin', $e->errors());
        }

        // The record itself is refused.
        try {
            $svc->sign($this->target, 'test', 1, 'Test doc', 'content');
            $this->fail('expected the signature to be refused');
        } catch (\RuntimeException|\Illuminate\Validation\ValidationException) {
        }
        $this->assertSame(0, DigitalSignature::count());
    }

    public function test_normal_signing_is_unchanged_when_not_impersonating(): void
    {
        $svc = app(DigitalSignatureService::class);
        $svc->setPin($this->admin, '123456');

        $this->actingAs($this->admin)->postJson('/_imp/sign', ['pin' => 'wrong'])->assertStatus(422);
        $this->assertSame(0, DigitalSignature::count());

        $this->postJson('/_imp/sign', ['pin' => '123456'])->assertOk()->assertHeaderMissing('X-Impersonation-Rehearsal');
        $this->assertSame(1, DigitalSignature::count());
        $this->assertSame(1, $this->markerCount() > 0 ? 1 : 0);
    }
}

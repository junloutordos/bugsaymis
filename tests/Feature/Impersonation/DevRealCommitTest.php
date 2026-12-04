<?php

namespace Tests\Feature\Impersonation;

use App\Models\AuditLog;
use App\Models\DigitalSignature;
use App\Models\Role;
use App\Models\User;
use App\Services\DigitalSignatureService;
use Database\Seeders\ImpersonationPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DevRealCommitTest extends TestCase
{
    use \Tests\Support\AssumesSignerPin;

    use RefreshDatabase;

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
        config(['filesystems.disks.s3' => ['driver' => 'local', 'root' => storage_path('framework/testing/disks/s3')]]);
        Storage::fake('s3');

        Route::middleware(['web', 'auth'])->post('/_imp/sign', function (Request $request) {
            $svc = app(DigitalSignatureService::class);
            $user = $request->user();
            if (! empty($user->signature_pin)) {
                abort_unless($svc->verifyPin($user, (string) $request->input('pin')), 422, 'The digital signature PIN is incorrect.');
            }
            $svc->sign($user, 'test', 1, 'Test doc', 'content');

            return response()->json(['ok' => true]);
        });
    }

    private function startAs(): void
    {
        $this->actingAs($this->admin)
            ->postJson(route('impersonate.start'), ['user_id' => $this->target->id, 'reason' => 'ERR-0199 repro'])->assertOk();
    }

    public function test_the_dev_routes_do_not_exist_when_the_flag_is_off(): void
    {
        config(['impersonation.allow_real_commit' => false]);
        $this->startAs();

        $this->postJson(route('impersonate.commit-mode'), ['enabled' => true])->assertNotFound();
        $this->postJson(route('impersonate.dev-reset-pin'), ['pin' => '654321'])->assertNotFound();
        $this->assertNull($this->target->fresh()->getRawOriginal('signature_pin'));
    }

    public function test_the_dev_routes_need_an_active_session(): void
    {
        config(['impersonation.allow_real_commit' => true]);

        $this->actingAs($this->admin)->postJson(route('impersonate.commit-mode'), ['enabled' => true])->assertForbidden();
        $this->postJson(route('impersonate.dev-reset-pin'), ['pin' => '654321'])->assertForbidden();
    }

    public function test_with_the_flag_on_the_admin_can_set_a_pin_and_sign_for_real(): void
    {
        config(['impersonation.allow_real_commit' => true]);
        $this->startAs();

        $this->postJson(route('impersonate.dev-reset-pin'), ['pin' => '654321'])->assertOk();
        $this->assertTrue(Hash::check('654321', $this->target->fresh()->signature_pin));

        // Still a rehearsal until real commit is switched on.
        $this->postJson('/_imp/sign', ['pin' => 'whatever'])->assertOk()->assertHeader('X-Impersonation-Rehearsal', '1');
        $this->assertSame(0, DigitalSignature::count());

        $this->postJson(route('impersonate.commit-mode'), ['enabled' => true])->assertOk();

        $this->postJson('/_imp/sign', ['pin' => '000000'])->assertStatus(422);          // the real PIN is now enforced
        $this->postJson('/_imp/sign', ['pin' => '654321'])->assertOk()->assertHeaderMissing('X-Impersonation-Rehearsal');
        $this->assertSame(1, DigitalSignature::count());

        $this->postJson(route('impersonate.commit-mode'), ['enabled' => false])->assertOk();
        $this->postJson('/_imp/sign', ['pin' => 'whatever'])->assertOk()->assertHeader('X-Impersonation-Rehearsal', '1');
        $this->assertSame(1, DigitalSignature::count());

        $this->assertTrue(AuditLog::where('action', 'impersonation.commit_mode')->exists());
        $this->assertTrue(AuditLog::where('action', 'impersonation.pin_reset')->exists());
    }

    public function test_commit_mode_cannot_be_forced_on_by_the_session_when_the_flag_is_off(): void
    {
        config(['impersonation.allow_real_commit' => false]);
        $this->startAs();
        $this->withSession(['impersonation_commit_real' => true]);

        $this->postJson('/_imp/sign')->assertOk()->assertHeader('X-Impersonation-Rehearsal', '1');
        $this->assertSame(0, DigitalSignature::count());
    }

    public function test_pin_must_be_six_digits(): void
    {
        config(['impersonation.allow_real_commit' => true]);
        $this->startAs();

        $this->postJson(route('impersonate.dev-reset-pin'), ['pin' => '12'])->assertStatus(422)->assertJsonValidationErrors('pin');
    }
}

<?php

namespace Tests\Feature\Impersonation;

use App\Models\ApprovalSnapshot;
use App\Models\AuditLog;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Impersonation\ImpersonationService;
use App\Services\NotificationService;
use App\Services\SnapshotService;
use Carbon\Carbon;
use Database\Seeders\ImpersonationPermissionSeeder;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** One test (or more) per Critical/Important finding of the final whole-branch review. */
class ReviewFixesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $target;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ImpersonationPermissionSeeder::class);
        $this->admin = User::factory()->create();
        $this->admin->roles()->attach(Role::firstOrCreate(['name' => 'Administrator'])->id);
        $staff = Role::firstOrCreate(['name' => 'Staff']);
        $this->target = User::factory()->create();
        $this->target->roles()->attach($staff->id);
        $staff->permissions()->syncWithoutDetaching([Permission::firstOrCreate(['name' => 'chat.access'], ['module' => 'Chat'])->id]);

        config(['filesystems.disks.s3' => ['driver' => 'local', 'root' => storage_path('framework/testing/disks/s3')], 'queue.default' => 'database']);
        Storage::fake('s3');

        Route::middleware(['web', 'auth'])->group(function () {
            Route::match(['GET', 'POST'], '/_imp/snapshot', function (Request $request) {
                app(SnapshotService::class)->recordApproval($request->user(), 'dc_approval', 1, 'approved', $request->user());

                return response()->json(['ok' => true]);
            })->name('imp.snapshot');
            Route::post('/_imp/plain', fn () => response()->json(['ok' => true]))->name('imp.plain');
            Route::get('/_imp/probe', fn () => 'ok')->name('imp.probe');
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function startAs(?User $target = null): void
    {
        $this->actingAs($this->admin)
            ->postJson(route('impersonate.start'), ['user_id' => ($target ?? $this->target)->id, 'reason' => 'ERR-0199 repro'])->assertOk();
    }

    private function req(): Request
    {
        $request = Request::create('/');
        $request->setLaravelSession($this->app['session.store']);
        $request->setUserResolver(fn () => Auth::user());
        $this->app->instance('request', $request);

        return $request;
    }

    // ── C1 ──────────────────────────────────────────────────────────────────

    public function test_c1_an_approval_snapshot_is_rehearsed_not_committed(): void
    {
        $this->startAs();

        $this->postJson('/_imp/snapshot')->assertOk()->assertHeader('X-Impersonation-Rehearsal', '1');

        $this->assertSame(0, ApprovalSnapshot::count());
    }

    public function test_c1_state_changing_get_routes_are_rehearsed_too(): void
    {
        $this->startAs();

        $this->getJson('/_imp/snapshot')->assertOk()->assertHeader('X-Impersonation-Rehearsal', '1');

        $this->assertSame(0, ApprovalSnapshot::count());
    }

    public function test_c1_snapshots_outside_the_rollback_scope_are_refused(): void
    {
        $request = $this->req();
        Auth::login($this->admin);
        app(ImpersonationService::class)->start($this->admin, $this->target, 'ERR-0199 repro', $request);

        $this->expectException(\RuntimeException::class);
        app(SnapshotService::class)->recordApproval($this->target, 'dc_approval', 1, 'approved', $this->target);
    }

    public function test_c1_every_committed_write_while_impersonating_is_audited_under_both_names(): void
    {
        $this->startAs();

        $this->postJson('/_imp/plain')->assertOk();

        $row = AuditLog::where('action', 'impersonation.action')->firstOrFail();
        $this->assertSame($this->target->id, (int) $row->user_id);
        $this->assertSame($this->admin->id, (int) $row->impersonator_id);
        $this->assertSame('imp.plain', $row->new_values['route']);
        $this->assertSame('POST', $row->new_values['method']);
    }

    // ── I1 ──────────────────────────────────────────────────────────────────

    public function test_i1_a_target_logged_out_without_invalidation_does_not_become_the_admin_after_expiry(): void
    {
        // The target was logged out (e.g. EnsurePshsEmail logs out but never invalidates), leaving the keys behind.
        $request = $this->req();
        $request->session()->put([
            'impersonator_id' => $this->admin->id, 'impersonation_started_at' => now()->subMinutes(61)->toIso8601String(),
            'impersonation_reason' => 'ERR-0199 repro', 'impersonation_kind' => 'employee', 'impersonation_target_id' => $this->target->id,
        ]);
        $this->assertGuest();

        $response = app(\App\Http\Middleware\EnforceImpersonation::class)->handle($request, fn () => response('passed'));

        $this->assertSame('passed', $response->getContent());
        $this->assertGuest();
        $this->assertNull($request->session()->get('impersonator_id'));
        $this->assertTrue(AuditLog::where('action', 'impersonation.ended')->where('new_values->why', 'orphaned')->exists());
    }

    public function test_i1_exit_never_logs_the_admin_in_for_a_different_user_in_the_browser(): void
    {
        $other = User::factory()->create();
        $other->roles()->attach(Role::where('name', 'Staff')->first()->id);
        $this->startAs();
        session()->put('impersonation_target_id', $this->target->id);
        Auth::login($other);                              // someone else signs in on the same browser

        $this->postJson(route('impersonate.leave'))->assertOk();

        $this->assertAuthenticatedAs($other);
        $this->assertNull(session('impersonator_id'));
    }

    public function test_i1_any_logout_clears_the_impersonation_keys(): void
    {
        $this->startAs();
        $this->assertNotNull(session('impersonator_id'));

        Auth::logout();

        $this->assertNull(session('impersonator_id'));
        $this->assertNull(session('impersonation_started_at'));
    }

    // ── I2 ──────────────────────────────────────────────────────────────────

    public function test_i2_no_realtime_or_push_notification_goes_to_real_people_while_impersonating(): void
    {
        Event::fake([\Illuminate\Broadcasting\BroadcastEvent::class]);
        $recipient = User::factory()->create();

        $this->req();
        NotificationService::notifyUser($recipient, 'itjr', 'ITJR-1', 'approved', '/x');
        Event::assertDispatched(\Illuminate\Broadcasting\BroadcastEvent::class);     // control: normally broadcast

        Event::fake([\Illuminate\Broadcasting\BroadcastEvent::class]);
        $request = $this->req();
        Auth::login($this->admin);
        app(ImpersonationService::class)->start($this->admin, $this->target, 'ERR-0199 repro', $request);
        NotificationService::notifyUser($recipient, 'itjr', 'ITJR-2', 'approved', '/x');
        Event::assertNotDispatched(\Illuminate\Broadcasting\BroadcastEvent::class);
    }

    // ── I3 ──────────────────────────────────────────────────────────────────

    public function test_i3_mail_stays_held_back_for_jobs_that_dispatch_more_jobs(): void
    {
        $request = $this->startAndKeepRequest();

        dispatch(new ParentJob);
        app(ImpersonationService::class)->leave($request);

        Artisan::call('queue:work', ['--once' => true, '--tries' => 1]);          // parent runs, queues the child
        $this->assertSame(1, DB::table('jobs')->count());
        Artisan::call('queue:work', ['--once' => true, '--tries' => 1]);          // child would send the mail
        $this->assertSame(0, count(app('mail.manager')->mailer('array')->getSymfonyTransport()->messages()));
    }

    private function startAndKeepRequest(): Request
    {
        $request = $this->req();
        Auth::login($this->admin);
        app(ImpersonationService::class)->start($this->admin, $this->target, 'ERR-0199 repro', $request);

        return $request;
    }

    // ── I4 ──────────────────────────────────────────────────────────────────

    public function test_i4_a_failing_sandbox_still_leaves_the_request_flagged_for_rollback(): void
    {
        config(['filesystems.disks.s3' => ['driver' => 'definitely-not-a-driver']]);
        $this->startAndKeepRequest();
        $svc = app(ImpersonationService::class);
        $svc->beginRehearsalScope();

        try {
            $svc->enterRehearsal();
            $this->fail('expected the sandbox failure to surface');
        } catch (\RuntimeException) {
        }

        $this->assertTrue($svc->isRehearsing(), 'a caller that swallows the exception must still get a rollback');
    }

    // ── I5 / I6 ─────────────────────────────────────────────────────────────

    public function test_i5_i6_irreversible_student_actions_and_chat_writes_are_blocked(): void
    {
        $names = (array) config('impersonation.blocked_routes');

        foreach ([
            'student-portal.sos.trigger', 'student-portal.teacher-evaluations.submit', 'student-portal.praise-surveys.submit',
            'student-portal.learn.quiz-attempts.submit', 'student-portal.learn.assignments.submit', 'student-portal.rh-leave-passes.store',
            'student-portal.admission-slips.store', 'chat.conversations.send', 'chat.conversations.start', 'chat.conversations.messages.delete',
        ] as $name) {
            $this->assertContains($name, $names, "{$name} must be blocked while viewing as someone");
            $this->assertTrue(Route::has($name), "{$name} does not exist");
        }
    }

    public function test_i6_sending_a_chat_message_as_the_target_is_refused(): void
    {
        $cid = DB::table('conversations')->insertGetId(['type' => 'direct', 'created_by' => $this->admin->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('conversation_user')->insert([
            ['conversation_id' => $cid, 'user_id' => $this->target->id, 'created_at' => now(), 'updated_at' => now()],
        ]);
        $this->startAs();

        $this->postJson(route('chat.conversations.send', $cid), ['body' => 'hi'])->assertForbidden();
        $this->assertSame(0, DB::table('messages')->count());
    }

    // ── I7 ──────────────────────────────────────────────────────────────────

    public function test_i7_real_commit_can_never_be_enabled_in_production(): void
    {
        config(['impersonation.allow_real_commit' => true]);
        $this->startAs();
        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class);   // enforced outside the testing env
        $this->app['env'] = 'production';

        $this->postJson(route('impersonate.commit-mode'), ['enabled' => true])->assertNotFound();
        $this->postJson(route('impersonate.dev-reset-pin'), ['pin' => '654321'])->assertNotFound();

        session()->put('impersonation_commit_real', true);
        $this->assertFalse(app(ImpersonationService::class)->commitRealEnabled());
    }
}

class ParentJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public function handle(): void
    {
        dispatch(new ChildMailJob);
    }
}

class ChildMailJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public function handle(): void
    {
        Mail::raw('hello', fn ($m) => $m->to('next.approver@crc.pshs.edu.ph')->subject('Needs your approval'));
    }
}

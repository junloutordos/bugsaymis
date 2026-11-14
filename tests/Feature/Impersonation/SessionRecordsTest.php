<?php

namespace Tests\Feature\Impersonation;

use App\Models\AuditLog;
use App\Models\ImpersonationSession;
use App\Models\Role;
use App\Models\Student;
use App\Models\StudentAuditLog;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Impersonation\ImpersonationService;
use App\Services\StudentAuditLogger;
use Carbon\Carbon;
use Database\Seeders\ImpersonationPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** The per-session record behind the View as page. */
class SessionRecordsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $target;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ImpersonationPermissionSeeder::class);
        $this->admin = User::factory()->create(['name' => 'Ada Admin']);
        $this->admin->roles()->attach(Role::firstOrCreate(['name' => 'Administrator'])->id);
        $this->target = User::factory()->create(['name' => 'Maria Santos']);
        $this->target->roles()->attach(Role::firstOrCreate(['name' => 'Staff'])->id);

        config(['filesystems.disks.s3' => ['driver' => 'local', 'root' => storage_path('framework/testing/disks/s3')]]);
        Storage::fake('s3');
        DB::table('students')->where('pisaysystemID', 'like', 'ZZ-SES-%')->delete();

        Route::middleware(['web', 'auth'])->group(function () {
            Route::post('/_ses/plain', fn () => response()->json(['ok' => true]))->name('ses.plain');
            Route::post('/_ses/sign', function (Request $request) {
                app(\App\Services\DigitalSignatureService::class)->assertSigningPin($request->user(), null);

                return response()->json(['ok' => true]);
            })->name('ses.sign');
            Route::post('/_ses/blocked', fn () => 'x')->name('ses.blocked');
            Route::get('/_ses/probe', fn () => 'ok')->name('ses.probe');
        });
        config(['impersonation.blocked_routes' => ['ses.blocked']]);
    }

    protected function tearDown(): void
    {
        DB::table('students')->where('pisaysystemID', 'like', 'ZZ-SES-%')->delete();
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function req(): Request
    {
        $request = Request::create('/');
        $request->setLaravelSession($this->app['session.store']);
        $request->setUserResolver(fn () => Auth::user());
        $this->app->instance('request', $request);

        return $request;
    }

    private function svcStart(): Request
    {
        $request = $this->req();
        Auth::login($this->admin);
        app(ImpersonationService::class)->start($this->admin, $this->target, 'ERR-0199 repro', $request);

        return $request;
    }

    private function startHttp(): void
    {
        $this->actingAs($this->admin)
            ->postJson(route('impersonate.start'), ['user_id' => $this->target->id, 'reason' => 'ERR-0199 repro'])->assertOk();
    }

    public function test_starting_records_a_session(): void
    {
        $this->svcStart();

        $s = ImpersonationSession::firstOrFail();
        $this->assertSame($this->admin->id, (int) $s->admin_id);
        $this->assertSame('employee', $s->kind);
        $this->assertSame($this->target->id, (int) $s->target_id);
        $this->assertSame('Maria Santos', $s->target_name);
        $this->assertSame(['Staff'], $s->target_roles);
        $this->assertSame('ERR-0199 repro', $s->reason);
        $this->assertNull($s->ended_at);
        $this->assertSame('live', $s->status);
        $this->assertSame($s->id, (int) session('impersonation_session_id'));
    }

    public function test_each_way_a_session_can_end_is_recorded(): void
    {
        $cases = ['manual' => 'exited', 'expired' => 'expired', 'orphaned' => 'signed_out', 'target_inactive' => 'account_closed'];

        foreach ($cases as $why => $expected) {
            ImpersonationSession::query()->delete();
            $request = $this->svcStart();

            app(ImpersonationService::class)->leave($request, $why);

            $s = ImpersonationSession::firstOrFail();
            $this->assertSame($expected, $s->end_reason, $why);
            $this->assertNotNull($s->ended_at, $why);
            $this->assertSame('ended', $s->status);
            $this->assertNull(session('impersonation_session_id'));
            Auth::logout();
        }
    }

    public function test_any_logout_closes_the_session_as_signed_out(): void
    {
        $this->svcStart();

        Auth::logout();

        $this->assertSame('signed_out', ImpersonationSession::firstOrFail()->end_reason);
    }

    public function test_a_session_never_closed_reads_as_timed_out_after_its_cap(): void
    {
        $this->svcStart();
        Carbon::setTestNow(now()->addMinutes(61));

        $s = ImpersonationSession::firstOrFail();

        $this->assertSame('timed_out', $s->status);
        $this->assertSame(3600, $s->duration_seconds);
    }

    public function test_student_sessions_are_recorded_too(): void
    {
        $id = DB::table('students')->insertGetId([
            'lastname' => 'ZZSES', 'firstname' => 'JUAN', 'batch' => '2029', 'pisaysystemID' => 'ZZ-SES-0001',
            'student_email' => 'zzses@crc.pshs.edu.ph', 'status' => 'Enrolled',
        ]);
        $request = $this->req();
        Auth::login($this->admin);

        app(ImpersonationService::class)->startStudent($this->admin, Student::find($id), 'Portal bug repro', $request);

        $s = ImpersonationSession::firstOrFail();
        $this->assertSame(['student', $id, 'ZZSES, JUAN', ['Student']], [$s->kind, (int) $s->target_id, $s->target_name, $s->target_roles]);

        app(ImpersonationService::class)->leave($request);
        $this->assertSame('exited', $s->fresh()->end_reason);
    }

    public function test_audit_rows_carry_the_session_id_including_start_and_end(): void
    {
        $request = $this->svcStart();
        $session = ImpersonationSession::firstOrFail();

        $row = AuditLogger::log(['action' => 'edit']);
        app(ImpersonationService::class)->leave($request);

        $this->assertSame($session->id, (int) $row->impersonation_session_id);
        $this->assertSame($session->id, (int) AuditLog::where('action', 'impersonation.started')->value('impersonation_session_id'));
        $this->assertSame($session->id, (int) AuditLog::where('action', 'impersonation.ended')->value('impersonation_session_id'));
    }

    public function test_student_portal_rows_carry_the_session_id(): void
    {
        $id = DB::table('students')->insertGetId([
            'lastname' => 'ZZSES', 'firstname' => 'ANA', 'batch' => '2029', 'pisaysystemID' => 'ZZ-SES-0002',
            'student_email' => 'zzses2@crc.pshs.edu.ph', 'status' => 'Enrolled',
        ]);
        $request = $this->req();
        Auth::login($this->admin);
        app(ImpersonationService::class)->startStudent($this->admin, Student::find($id), 'Portal bug repro', $request);

        $log = StudentAuditLogger::log(['category' => 'write', 'action' => 'profile.save'], $request);

        $this->assertSame(ImpersonationSession::firstOrFail()->id, (int) $log->impersonation_session_id);
    }

    public function test_activity_counters_follow_what_happens_in_the_session(): void
    {
        $this->startHttp();
        $session = ImpersonationSession::firstOrFail();

        $this->postJson('/_ses/plain')->assertOk();                       // a committed change
        $this->postJson('/_ses/plain')->assertOk();
        $this->postJson('/_ses/sign')->assertOk();                         // a rehearsal
        $this->postJson('/_ses/blocked')->assertForbidden();               // a blocked attempt
        config(['queue.default' => 'sync']);
        Mail::raw('hi', fn ($m) => $m->to('x@crc.pshs.edu.ph')->subject('s')); // a held-back email

        $s = $session->fresh();
        $this->assertSame([2, 1, 1, 1], [$s->actions_count, $s->rehearsals_count, $s->blocked_count, $s->mail_held_count]);
        $this->assertSame($session->id, (int) AuditLog::where('action', 'impersonation.blocked')->value('impersonation_session_id'));
        $this->assertSame($session->id, (int) AuditLog::where('action', 'impersonation.mail_suppressed')->value('impersonation_session_id'));
    }

    public function test_the_migration_is_additive(): void
    {
        $this->assertTrue(Schema::hasTable('impersonation_sessions'));
        $this->assertTrue(Schema::hasColumn('audit_logs', 'impersonation_session_id'));
        $this->assertTrue(Schema::hasColumn('student_audit_logs', 'impersonation_session_id'));
    }
}

<?php

namespace Tests\Feature\Impersonation;

use App\Models\AuditLog;
use App\Models\Role;
use App\Models\User;
use App\Services\Impersonation\ImpersonationService;
use App\Support\Impersonation\SandboxS3Adapter;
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
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\Config;
use League\Flysystem\Local\LocalFilesystemAdapter;
use Tests\TestCase;

class SideEffectsTest extends TestCase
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
        $this->target = User::factory()->create();
        $staff = Role::firstOrCreate(['name' => 'Staff']);
        $this->target->roles()->attach($staff->id);
        $staff->permissions()->syncWithoutDetaching([\App\Models\Permission::firstOrCreate(['name' => 'chat.access'], ['module' => 'Chat'])->id]);
    }

    private function req(): Request
    {
        $request = Request::create('/');
        $request->setLaravelSession($this->app['session.store']);
        $request->setUserResolver(fn () => Auth::user());
        $this->app->instance('request', $request);

        return $request;
    }

    private function startImpersonating(): Request
    {
        $request = $this->req();
        Auth::login($this->admin);
        app(ImpersonationService::class)->start($this->admin, $this->target, 'ERR-0199 repro', $request);

        return $request;
    }

    private function sentCount(): int
    {
        return count(app('mail.manager')->mailer('array')->getSymfonyTransport()->messages());
    }

    private function sendMail(): void
    {
        Mail::raw('hello', fn ($m) => $m->to('next.approver@crc.pshs.edu.ph')->subject('Needs your approval'));
    }

    // ── Mail ────────────────────────────────────────────────────────────────

    public function test_mail_is_held_back_and_audited_while_impersonating(): void
    {
        $this->startImpersonating();

        $this->sendMail();

        $this->assertSame(0, $this->sentCount());
        $row = AuditLog::where('action', 'impersonation.mail_suppressed')->firstOrFail();
        $this->assertSame('Needs your approval', $row->new_values['subject']);
        $this->assertSame(['next.approver@crc.pshs.edu.ph'], $row->new_values['to']);
    }

    public function test_mail_is_delivered_normally_when_not_impersonating(): void
    {
        $this->req();

        $this->sendMail();

        $this->assertSame(1, $this->sentCount());
    }

    public function test_mail_queued_during_a_session_stays_held_back_when_the_worker_runs_it_later(): void
    {
        config(['queue.default' => 'database']);
        $request = $this->startImpersonating();

        dispatch(new SendProbeMail);
        $this->assertStringContainsString('impersonation_suppress', DB::table('jobs')->value('payload'));

        app(ImpersonationService::class)->leave($request);       // the worker has no session of its own
        Artisan::call('queue:work', ['--once' => true, '--tries' => 1]);

        $this->assertSame(0, DB::table('jobs')->count(), 'the job ran');
        $this->assertSame(0, $this->sentCount());

        $this->sendMail();                                        // the flag must not leak to later mail
        $this->assertSame(1, $this->sentCount());
    }

    public function test_jobs_queued_outside_a_session_are_untouched(): void
    {
        config(['queue.default' => 'database']);
        $this->req();

        dispatch(new SendProbeMail);
        $this->assertStringNotContainsString('impersonation_suppress', DB::table('jobs')->value('payload'));
        Artisan::call('queue:work', ['--once' => true, '--tries' => 1]);

        $this->assertSame(1, $this->sentCount());
    }

    // ── S3 sandbox ──────────────────────────────────────────────────────────

    private function tempAdapter(string $label): LocalFilesystemAdapter
    {
        $dir = sys_get_temp_dir().'/imp-sandbox-'.$label.'-'.uniqid();
        mkdir($dir, 0777, true);

        return new LocalFilesystemAdapter($dir);
    }

    public function test_sandbox_adapter_writes_to_the_sandbox_and_reads_through_to_the_real_store(): void
    {
        $real = $this->tempAdapter('real');
        $sandbox = $this->tempAdapter('box');
        $real->write('signatures/a.png', 'REAL', new Config);
        $adapter = new SandboxS3Adapter($real, $sandbox);

        $adapter->write('docs/new.pdf', 'NEW', new Config);

        $this->assertTrue($sandbox->fileExists('docs/new.pdf'));
        $this->assertFalse($real->fileExists('docs/new.pdf'), 'writes never reach the real store');
        $this->assertSame('NEW', $adapter->read('docs/new.pdf'));
        $this->assertSame('REAL', $adapter->read('signatures/a.png'), 'reads fall through to the real store');
    }

    public function test_sandbox_adapter_never_deletes_or_overwrites_real_files(): void
    {
        $real = $this->tempAdapter('real');
        $real->write('signatures/a.png', 'REAL', new Config);
        $adapter = new SandboxS3Adapter($real, $this->tempAdapter('box'));

        $adapter->delete('signatures/a.png');
        $this->assertFalse($adapter->fileExists('signatures/a.png'), 'looks deleted to the request');
        $this->assertSame('REAL', $real->read('signatures/a.png'), 'but the real file is untouched');

        $adapter->write('signatures/a.png', 'REPLACED', new Config);
        $this->assertSame('REPLACED', $adapter->read('signatures/a.png'));
        $this->assertSame('REAL', $real->read('signatures/a.png'));
    }

    public function test_sandbox_adapter_move_and_copy_leave_the_real_source_alone(): void
    {
        $real = $this->tempAdapter('real');
        $real->write('a.txt', 'A', new Config);
        $adapter = new SandboxS3Adapter($real, $this->tempAdapter('box'));

        $adapter->copy('a.txt', 'b.txt', new Config);
        $adapter->move('a.txt', 'c.txt', new Config);

        $this->assertSame('A', $adapter->read('b.txt'));
        $this->assertSame('A', $adapter->read('c.txt'));
        $this->assertFalse($adapter->fileExists('a.txt'));
        $this->assertTrue($real->fileExists('a.txt'));
        $this->assertFalse($real->fileExists('b.txt'));
    }

    public function test_rehearsal_swaps_the_s3_disk_for_the_sandbox_and_restores_it(): void
    {
        config(['filesystems.disks.s3' => ['driver' => 'local', 'root' => storage_path('framework/testing/disks/s3')]]);
        Storage::fake('s3');
        $original = Storage::disk('s3');
        $original->put('signatures/a.png', 'REAL');
        $this->startImpersonating();
        $svc = app(ImpersonationService::class);

        $svc->beginRehearsalScope();
        $this->assertTrue($svc->enterRehearsal());

        Storage::disk('s3')->put('docs/new.pdf', 'NEW');
        Storage::disk('s3')->delete('signatures/a.png');

        $this->assertSame('REAL', $original->get('signatures/a.png'), 'real file survives a rehearsal delete');
        $this->assertFalse($original->exists('docs/new.pdf'));
        $this->assertTrue($original->exists('impersonation-sandbox/docs/new.pdf'), 'the write landed under the sandbox prefix');
        $this->assertSame('NEW', Storage::disk('s3')->get('docs/new.pdf'));

        $svc->endRehearsalScope();
        $this->assertSame($original, Storage::disk('s3'));
    }

    public function test_rehearsal_fails_closed_when_the_sandbox_cannot_be_built(): void
    {
        config(['filesystems.disks.s3' => ['driver' => 'definitely-not-a-driver']]);
        $this->startImpersonating();
        $svc = app(ImpersonationService::class);
        $svc->beginRehearsalScope();

        $this->expectException(\RuntimeException::class);
        $svc->enterRehearsal();
    }

    // ── Chat read receipts ──────────────────────────────────────────────────

    private function conversationWithUnreadMessage(): int
    {
        $other = User::factory()->create();
        $cid = DB::table('conversations')->insertGetId(['type' => 'direct', 'created_by' => $other->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('conversation_user')->insert([
            ['conversation_id' => $cid, 'user_id' => $other->id, 'created_at' => now(), 'updated_at' => now()],
            ['conversation_id' => $cid, 'user_id' => $this->target->id, 'created_at' => now(), 'updated_at' => now()],
        ]);
        DB::table('messages')->insert(['conversation_id' => $cid, 'sender_id' => $other->id, 'body' => 'hi', 'created_at' => now(), 'updated_at' => now()]);

        return $cid;
    }

    public function test_viewing_chat_as_someone_does_not_mark_their_messages_read(): void
    {
        $cid = $this->conversationWithUnreadMessage();
        $this->actingAs($this->admin)
            ->postJson(route('impersonate.start'), ['user_id' => $this->target->id, 'reason' => 'ERR-0199 repro'])->assertOk();

        $this->postJson(route('chat.conversations.read', $cid))->assertOk()->assertJson(['read' => true]);
        $this->getJson(route('chat.conversations.messages', $cid))->assertOk();

        $this->assertNull(DB::table('messages')->where('conversation_id', $cid)->value('read_at'));
        $this->assertNull(DB::table('conversation_user')->where('conversation_id', $cid)->where('user_id', $this->target->id)->value('last_read_at'));
    }

    public function test_chat_read_receipts_still_work_for_the_real_user(): void
    {
        $cid = $this->conversationWithUnreadMessage();

        $this->actingAs($this->target)->postJson(route('chat.conversations.read', $cid))->assertOk();

        $this->assertNotNull(DB::table('messages')->where('conversation_id', $cid)->value('read_at'));
    }
}

class SendProbeMail implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public function handle(): void
    {
        Mail::raw('hello', fn ($m) => $m->to('next.approver@crc.pshs.edu.ph')->subject('Needs your approval'));
    }
}

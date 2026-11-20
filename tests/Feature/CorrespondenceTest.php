<?php

namespace Tests\Feature;

use App\Jobs\SendCorrespondenceNotice;
use App\Mail\CorrespondenceNoticeMail;
use App\Models\Correspondence\Correspondence;
use App\Models\Correspondence\CorrespondenceRecipient;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CorrespondenceTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role): User
    {
        $r = Role::firstOrCreate(['name' => $role]);
        $u = User::factory()->create();
        $u->roles()->attach($r->id);

        return $u;
    }

    private function grant(string $role, array $perms): void
    {
        $r = Role::firstOrCreate(['name' => $role]);
        foreach ($perms as $p) {
            $perm = \App\Models\Permission::firstOrCreate(['name' => $p], ['module' => 'RMU Correspondence', 'description' => $p]);
            $r->permissions()->syncWithoutDetaching($perm);
        }
    }

    private function student(array $o = []): int
    {
        return (int) DB::table('students')->insertGetId(array_merge([
            'lastname' => 'Dela Cruz', 'firstname' => 'Juan', 'birthday' => '2010-03-04',
            'memailaddress' => 'mama@example.com', 'femailaddress' => 'papa@example.com',
        ], $o));
    }

    private function pdf(): string
    {
        return 'data:application/pdf;base64,' . base64_encode("%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF");
    }

    private function filed(User $requester, ?int $studentId = null): Correspondence
    {
        Storage::fake('s3');
        $this->actingAs($requester)->post(route('correspondences.store'), [
            'student_id' => $studentId ?? $this->student(), 'type' => 'academic',
            'subject' => 'Grades', 'file_base64' => $this->pdf(), 'file_name' => 'letter.pdf',
        ])->assertRedirect();

        return Correspondence::latest('id')->first();
    }

    private function rmu(): User
    {
        $this->grant('Records', ['rmu.correspondences.view', 'rmu.correspondences.send']);

        return $this->user('Records');
    }

    private function requester(): User
    {
        $this->grant('Faculty', ['rmu.correspondences.create']);

        return $this->user('Faculty');
    }

    public function test_requester_files_letter_and_gets_reference(): void
    {
        $c = $this->filed($this->requester());

        $this->assertSame('pending', $c->status);
        $this->assertMatchesRegularExpression('/^RMU-\d{4}-0001$/', $c->reference_no);
        Storage::disk('s3')->assertExists($c->file_path);
    }

    public function test_non_pdf_is_rejected(): void
    {
        Storage::fake('s3');
        $this->actingAs($this->requester())->post(route('correspondences.store'), [
            'student_id' => $this->student(), 'type' => 'academic', 'subject' => 'x',
            'file_base64' => 'data:application/pdf;base64,' . base64_encode('not a pdf'), 'file_name' => 'a.pdf',
        ])->assertSessionHasErrors('file_base64');

        $this->assertSame(0, Correspondence::count());
    }

    public function test_requester_sees_only_own_and_rmu_sees_all(): void
    {
        $a = $this->requester();
        $this->filed($a);
        $b = $this->user('Faculty');
        $this->filed($b);

        $this->actingAs($a)->get(route('correspondences.index'))
            ->assertInertia(fn ($p) => $p->where('correspondences.total', 1));
        $this->actingAs($this->rmu())->get(route('correspondences.index'))
            ->assertInertia(fn ($p) => $p->where('correspondences.total', 2));
    }

    public function test_requester_cannot_release_or_open_others_letter(): void
    {
        $a = $this->requester();
        $c = $this->filed($a);
        $other = $this->user('Faculty');

        $this->actingAs($a)->post(route('correspondences.release', $c->id), ['recipients' => []])->assertForbidden();
        $this->actingAs($other)->get(route('correspondences.show', $c->id))->assertForbidden();
    }

    public function test_release_blocked_without_valid_recipient(): void
    {
        Queue::fake();
        $c = $this->filed($this->requester(), $this->student(['memailaddress' => '', 'femailaddress' => 'not-an-email']));

        $this->actingAs($this->rmu())->post(route('correspondences.release', $c->id), [
            'recipients' => [
                ['relationship' => 'mother', 'email' => '', 'send' => true],
                ['relationship' => 'father', 'email' => 'not-an-email', 'send' => true],
            ],
        ])->assertSessionHasErrors();

        $this->assertSame('pending', $c->fresh()->status);
        Queue::assertNothingPushed();
    }

    public function test_manual_address_requires_confirmation_then_releases(): void
    {
        Queue::fake();
        $c = $this->filed($this->requester(), $this->student(['memailaddress' => '']));
        $rmu = $this->rmu();

        $this->actingAs($rmu)->post(route('correspondences.release', $c->id), [
            'recipients' => [['relationship' => 'mother', 'email' => 'new@example.com', 'send' => true]],
        ])->assertSessionHasErrors('recipients.mother');

        $this->actingAs($rmu)->post(route('correspondences.release', $c->id), [
            'recipients' => [['relationship' => 'mother', 'email' => 'new@example.com', 'email_confirmation' => 'NEW@example.com', 'send' => true]],
        ])->assertSessionHasNoErrors();

        $c->refresh();
        $this->assertSame('released', $c->status);
        $r = $c->recipients()->first();
        $this->assertSame('manual', $r->email_source);
        // one-off address: student record untouched unless the box was ticked
        $this->assertSame('', (string) DB::table('students')->where('id', $c->student_id)->value('memailaddress'));
        Queue::assertPushed(SendCorrespondenceNotice::class, 1);
    }

    public function test_update_record_checkbox_writes_back_to_student(): void
    {
        Queue::fake();
        $c = $this->filed($this->requester());

        $this->actingAs($this->rmu())->post(route('correspondences.release', $c->id), [
            'recipients' => [['relationship' => 'mother', 'email' => 'fresh@example.com', 'email_confirmation' => 'fresh@example.com', 'send' => true, 'update_record' => true]],
        ])->assertSessionHasNoErrors();

        $this->assertSame('fresh@example.com', DB::table('students')->where('id', $c->student_id)->value('memailaddress'));
    }

    public function test_notice_email_has_no_letter_content_and_link_works_only_after_dob(): void
    {
        Storage::fake('s3');
        Mail::fake();
        $c = $this->filed($this->requester());

        $this->actingAs($this->rmu())->post(route('correspondences.release', $c->id), [
            'recipients' => [['relationship' => 'mother', 'email' => 'mama@example.com', 'send' => true]],
        ])->assertSessionHasNoErrors();

        // sync queue in tests: job already ran
        $url = null;
        Mail::assertSent(CorrespondenceNoticeMail::class, function ($m) use (&$url) {
            $url = $m->viewUrl;
            $html = $m->render();
            $this->assertStringNotContainsString('Grades', $html);        // subject
            $this->assertStringNotContainsString('Juan', $html);          // scholar name
            $this->assertStringNotContainsString('Dela Cruz', $html);

            return true;
        });

        $token = basename(parse_url($url, PHP_URL_PATH));

        // file is not reachable before verification
        $this->get(route('correspondence.public.file', $token))->assertNotFound();

        // wrong DOB, then right DOB
        $this->post(route('correspondence.public.verify', $token), ['birthday' => '2011-01-01'])->assertSessionHasErrors('birthday');
        $this->post(route('correspondence.public.verify', $token), ['birthday' => '2010-03-04'])->assertRedirect();

        $this->get(route('correspondence.public.file', $token))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertNotNull($c->recipients()->first()->first_accessed_at);
        $this->assertSame('Accessed', $c->fresh()->trackingStatus());
    }

    public function test_link_locks_after_five_wrong_birthdays(): void
    {
        Storage::fake('s3');
        Mail::fake();
        $c = $this->filed($this->requester());
        $this->actingAs($this->rmu())->post(route('correspondences.release', $c->id), [
            'recipients' => [['relationship' => 'mother', 'email' => 'mama@example.com', 'send' => true]],
        ]);
        $url = null;
        Mail::assertSent(CorrespondenceNoticeMail::class, function ($m) use (&$url) { $url = $m->viewUrl; return true; });
        $token = basename(parse_url($url, PHP_URL_PATH));

        for ($i = 0; $i < 5; $i++) {
            $this->post(route('correspondence.public.verify', $token), ['birthday' => '2000-01-01']);
        }

        $this->assertNotNull($c->recipients()->first()->locked_at);
        // even the correct birthday no longer works
        $this->post(route('correspondence.public.verify', $token), ['birthday' => '2010-03-04']);
        $this->get(route('correspondence.public.file', $token))->assertNotFound();
    }

    public function test_resend_invalidates_old_link(): void
    {
        Storage::fake('s3');
        Mail::fake();
        $c = $this->filed($this->requester());
        $rmu = $this->rmu();
        $this->actingAs($rmu)->post(route('correspondences.release', $c->id), [
            'recipients' => [['relationship' => 'mother', 'email' => 'mama@example.com', 'send' => true]],
        ]);
        $first = null;
        Mail::assertSent(CorrespondenceNoticeMail::class, function ($m) use (&$first) { $first = basename(parse_url($m->viewUrl, PHP_URL_PATH)); return true; });

        $r = $c->recipients()->first();
        $this->actingAs($rmu)->post(route('correspondences.recipients.resend', [$c->id, $r->id]))->assertRedirect();

        $this->assertNull(CorrespondenceRecipient::findByToken($first));
        Mail::assertSent(CorrespondenceNoticeMail::class, 2);
    }

    public function test_return_then_requester_resubmits(): void
    {
        $req = $this->requester();
        $c = $this->filed($req);

        $this->actingAs($this->rmu())->post(route('correspondences.return', $c->id), ['reason' => 'Unsigned'])->assertRedirect();
        $this->assertSame('returned', $c->fresh()->status);

        $this->actingAs($req)->put(route('correspondences.update', $c->id), [
            'student_id' => $c->student_id, 'type' => 'academic', 'subject' => 'Grades v2',
        ])->assertRedirect();
        $this->assertSame('pending', $c->fresh()->status);
    }

    public function test_released_letter_cannot_be_withdrawn_or_deleted(): void
    {
        Queue::fake();
        $req = $this->requester();
        $c = $this->filed($req);
        $this->actingAs($this->rmu())->post(route('correspondences.release', $c->id), [
            'recipients' => [['relationship' => 'mother', 'email' => 'mama@example.com', 'send' => true]],
        ]);

        $this->actingAs($req)->post(route('correspondences.withdraw', $c->id))->assertStatus(422);
        $this->assertSame('released', $c->fresh()->status);
    }

    public function test_release_blocked_when_student_has_no_birthday(): void
    {
        Queue::fake();
        $c = $this->filed($this->requester(), $this->student(['birthday' => '0000-00-00']));

        $this->actingAs($this->rmu())->post(route('correspondences.release', $c->id), [
            'recipients' => [['relationship' => 'mother', 'email' => 'mama@example.com', 'send' => true]],
        ])->assertSessionHasErrors('recipients');
        $this->assertSame('pending', $c->fresh()->status);
    }

    public function test_failed_delivery_alerts_rmu(): void
    {
        Mail::fake(); // not Queue::fake: the in-app notification itself is queued
        $c = $this->filed($this->requester());
        $rmu = $this->rmu();
        $this->actingAs($rmu)->post(route('correspondences.release', $c->id), [
            'recipients' => [['relationship' => 'mother', 'email' => 'mama@example.com', 'send' => true]],
        ]);
        $recipient = $c->recipients()->first();

        (new SendCorrespondenceNotice($recipient->id))->failed(new \RuntimeException('smtp down'));

        $this->assertTrue(DB::table('notifications')->where('notifiable_id', $rmu->id)->exists());
    }
}

<?php

namespace Tests\Feature\ALP;

use App\Jobs\NotifyAlpNoticeJob;
use App\Mail\AlpNoticeMail;
use App\Models\ALP\AlpMembership;
use App\Models\ALP\AlpNotice;
use App\Models\ALP\AlpProgram;
use App\Models\ALP\AlpProgramCycle;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Student;
use App\Models\StudentDeviceToken;
use App\Models\User;
use App\Services\ALP\AlpNoticeService;
use App\Services\StudentAttendance\FcmService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class NotifyAlpNoticeJobTest extends TestCase
{
    use RefreshDatabase;

    private SchoolYear $sy;
    private $fcm;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->sy = SchoolYear::create(['name' => '2026-2027', 'start_date' => '2026-07-01', 'end_date' => '2027-06-30', 'is_current' => true, 'status' => 'active']);
        // A recording stand-in for FCM: never talks to Firebase. Tokens starting with "bad" fail.
        $this->fcm = new class extends FcmService {
            public array $sent = [];
            public function __construct() {}
            public function send(string $token, string $title, string $body, array $data = []): bool
            {
                if (str_starts_with($token, 'bad')) {
                    throw new \RuntimeException('push failed');
                }
                $this->sent[] = compact('token', 'title', 'body', 'data');

                return true;
            }
        };
        $this->app->instance(FcmService::class, $this->fcm);
    }

    private function cycle(): AlpProgramCycle
    {
        $program = AlpProgram::create(['code' => 'ALP-'.uniqid(), 'name' => 'Club '.uniqid(), 'status' => 'active']);

        return AlpProgramCycle::create(['alp_program_id' => $program->id, 'school_year_id' => $this->sy->id, 'status' => 'accredited']);
    }

    private function student(AlpProgramCycle $cycle, ?string $email, ?string $token = null, string $status = 'active'): Student
    {
        $id = (int) DB::table('students')->insertGetId(['lastname' => 'Cruz', 'firstname' => 'Ana '.uniqid(), 'student_email' => $email]);
        AlpMembership::create(['alp_program_cycle_id' => $cycle->id, 'school_year_id' => $this->sy->id, 'student_id' => $id, 'status' => $status, 'joined_at' => '2026-07-20']);
        if ($token) {
            StudentDeviceToken::create(['student_id' => $id, 'fcm_token' => $token]);
        }

        return Student::find($id);
    }

    private function notice(array $cycles, array $overrides = []): AlpNotice
    {
        $coordinator = User::factory()->create();
        $role = Role::create(['name' => 'Coord '.uniqid()]);
        $role->permissions()->attach(Permission::firstOrCreate(['name' => 'alp.manage'], ['module' => 'ALP', 'description' => 'alp.manage'])->id);
        $coordinator->roles()->attach($role->id);
        $notice = app(AlpNoticeService::class)->create($coordinator, array_merge([
            'school_year_id' => $this->sy->id, 'category' => 'class_suspension', 'title' => 'Suspension of classes', 'body' => '<p>No classes.</p>',
            'memo_no' => 'OCD-2026-112', 'date_issued' => '2026-11-10', 'effective_from' => '2026-11-12', 'audience' => 'selected',
        ], $overrides), collect($cycles)->pluck('id')->all());

        return $notice;
    }

    private function dispatchJob(AlpNotice $notice): void
    {
        (new NotifyAlpNoticeJob($notice->id))->handle($this->fcm);
    }

    public function test_each_active_member_gets_one_push_and_one_email(): void
    {
        $cycle = $this->cycle();
        $this->student($cycle, 'a@crc.pshs.edu.ph', 'tok-a');
        $this->student($cycle, 'b@crc.pshs.edu.ph');            // email only
        $this->student($cycle, null, 'tok-c');                  // push only
        $this->student($cycle, null);                           // nothing to reach
        $this->student($cycle, 'gone@crc.pshs.edu.ph', 'tok-gone', 'inactive'); // left the club

        $this->dispatchJob($this->notice([$cycle]));

        $this->assertSame(['tok-a', 'tok-c'], collect($this->fcm->sent)->pluck('token')->sort()->values()->all());
        Mail::assertSent(AlpNoticeMail::class, 2);
        Mail::assertSent(AlpNoticeMail::class, fn ($m) => $m->hasTo('a@crc.pshs.edu.ph'));
        Mail::assertNotSent(AlpNoticeMail::class, fn ($m) => $m->hasTo('gone@crc.pshs.edu.ph'));
    }

    public function test_a_notice_for_two_clubs_reaches_the_members_of_both_once_each(): void
    {
        $one = $this->cycle();
        $two = $this->cycle();
        $other = $this->cycle();
        $this->student($one, 'one@crc.pshs.edu.ph', 'tok-1');
        $this->student($two, 'two@crc.pshs.edu.ph', 'tok-2');
        $this->student($other, 'other@crc.pshs.edu.ph', 'tok-3');   // a club the notice is not for

        $this->dispatchJob($this->notice([$one, $two]));

        $this->assertSame(['tok-1', 'tok-2'], collect($this->fcm->sent)->pluck('token')->sort()->values()->all());
        Mail::assertSent(AlpNoticeMail::class, 2);
        Mail::assertNotSent(AlpNoticeMail::class, fn ($m) => $m->hasTo('other@crc.pshs.edu.ph'));
    }

    public function test_the_notification_is_claimed_once_so_a_rerun_sends_nothing_more(): void
    {
        $cycle = $this->cycle();
        $this->student($cycle, 'a@crc.pshs.edu.ph', 'tok-a');
        $notice = $this->notice([$cycle]);

        $this->dispatchJob($notice);
        $this->dispatchJob($notice);

        $this->assertCount(1, $this->fcm->sent);
        Mail::assertSent(AlpNoticeMail::class, 1);
        $this->assertNotNull($notice->fresh()->notified_at);
    }

    public function test_a_record_only_notice_sends_nothing(): void
    {
        $cycle = $this->cycle();
        $this->student($cycle, 'a@crc.pshs.edu.ph', 'tok-a');
        $notice = $this->notice([$cycle], ['record_only' => true]);

        $this->dispatchJob($notice);

        $this->assertCount(0, $this->fcm->sent);
        Mail::assertNothingSent();
        $this->assertNull($notice->fresh()->notified_at);
    }

    public function test_an_archived_notice_sends_nothing(): void
    {
        $cycle = $this->cycle();
        $this->student($cycle, 'a@crc.pshs.edu.ph', 'tok-a');
        $notice = $this->notice([$cycle]);
        $notice->update(['status' => 'archived']);

        $this->dispatchJob($notice);

        $this->assertCount(0, $this->fcm->sent);
        Mail::assertNothingSent();
    }

    public function test_one_failing_push_does_not_stop_the_rest(): void
    {
        $cycle = $this->cycle();
        $this->student($cycle, 'first@crc.pshs.edu.ph', 'bad-token');
        $this->student($cycle, 'second@crc.pshs.edu.ph', 'tok-ok');

        $this->dispatchJob($this->notice([$cycle]));

        $this->assertSame(['tok-ok'], collect($this->fcm->sent)->pluck('token')->all());
        Mail::assertSent(AlpNoticeMail::class, 2);
    }

    public function test_the_email_names_the_notice_and_its_dates_without_leaking_other_students(): void
    {
        $cycle = $this->cycle();
        $this->student($cycle, 'a@crc.pshs.edu.ph');
        $notice = $this->notice([$cycle]);

        $this->dispatchJob($notice);

        Mail::assertSent(AlpNoticeMail::class, function (AlpNoticeMail $mail) {
            $html = $mail->render();

            return str_contains($mail->envelope()->subject, 'Suspension of classes')
                && str_contains($html, 'OCD-2026-112')
                && str_contains($html, 'Nov 12, 2026');
        });
    }
}

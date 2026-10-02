<?php

namespace Tests\Feature\Mobile;

use App\Jobs\NotifyAnnouncementJob;
use App\Models\Administration\Announcement;
use App\Models\Student;
use App\Models\StudentCredential;
use App\Models\StudentDeviceToken;
use App\Models\User;
use App\Services\StudentAttendance\FcmService;
use App\Services\StudentAttendance\StudentPushService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Google-login students have no student_credentials row (prod: 0 rows for 681 enrolled students), so
 * their FCM token needs its own home. StudentDeviceToken is that home; credential token stays a fallback.
 */
class StudentDeviceTokenTest extends TestCase
{
    use RefreshDatabase;

    private function googleStudent(string $pid = 'GOOG-1'): Student
    {
        $id = DB::table('students')->insertGetId(['pisaysystemID' => $pid, 'firstname' => 'Go', 'lastname' => 'Ogle']);

        return Student::find($id);
    }

    public function test_student_without_a_credential_can_register_a_token(): void
    {
        $student = $this->googleStudent();
        Sanctum::actingAs($student, ['*']);

        $this->putJson('/api/mobile/fcm-token', ['fcm_token' => 'tok-1'])->assertOk();

        $this->assertSame('tok-1', StudentDeviceToken::where('student_id', $student->id)->value('fcm_token'));
        $this->assertSame('tok-1', StudentDeviceToken::forStudent($student->id));
    }

    public function test_refreshing_the_token_overwrites_the_single_row(): void
    {
        $student = $this->googleStudent();
        Sanctum::actingAs($student, ['*']);

        $this->putJson('/api/mobile/fcm-token', ['fcm_token' => 'tok-1'])->assertOk();
        $this->putJson('/api/mobile/fcm-token', ['fcm_token' => 'tok-2'])->assertOk();

        $this->assertSame(1, StudentDeviceToken::where('student_id', $student->id)->count());
        $this->assertSame('tok-2', StudentDeviceToken::forStudent($student->id));
    }

    public function test_credential_token_is_still_used_as_a_fallback(): void
    {
        $student = $this->googleStudent('GOOG-2');
        StudentCredential::create([
            'student_id' => $student->id, 'email' => 'old@example.com', 'password' => bcrypt('x'),
            'status' => 'active', 'email_verified_at' => now(), 'fcm_device_token' => 'cred-tok',
        ]);

        $this->assertSame('cred-tok', StudentDeviceToken::forStudent($student->id));

        StudentDeviceToken::create(['student_id' => $student->id, 'fcm_token' => 'device-tok']);
        $this->assertSame('device-tok', StudentDeviceToken::forStudent($student->id)); // new table wins
    }

    public function test_no_token_anywhere_returns_null(): void
    {
        $this->assertNull(StudentDeviceToken::forStudent($this->googleStudent('GOOG-3')->id));
    }

    public function test_student_push_service_reaches_a_student_with_only_a_device_token(): void
    {
        $student = $this->googleStudent('GOOG-4');
        StudentDeviceToken::create(['student_id' => $student->id, 'fcm_token' => 'device-tok']);

        $fcm = $this->mock(FcmService::class);
        $fcm->shouldReceive('send')->once()->with('device-tok', 'T', 'B', ['k' => 'v'])->andReturn(true);

        $this->assertTrue(app(StudentPushService::class)->send($student->id, 'T', 'B', ['k' => 'v']));
    }

    public function test_student_push_service_returns_false_without_any_token(): void
    {
        $student = $this->googleStudent('GOOG-5');
        $this->mock(FcmService::class)->shouldNotReceive('send');

        $this->assertFalse(app(StudentPushService::class)->send($student->id, 'T', 'B'));
    }

    public function test_announcement_push_reaches_a_student_with_only_a_device_token(): void
    {
        $student = $this->googleStudent('GOOG-6');
        StudentDeviceToken::create(['student_id' => $student->id, 'fcm_token' => 'device-tok']);
        $announcement = Announcement::create([
            'title' => 'Student Notice', 'body' => 'Body', 'audience' => 'students',
            'status' => 'published', 'published_at' => now(), 'created_by' => User::factory()->create()->id,
        ]);

        $fcm = $this->mock(FcmService::class);
        $fcm->shouldReceive('send')->once()->with('device-tok', 'New Announcement', 'Student Notice', [
            'type' => 'announcement', 'announcement_id' => (string) $announcement->id,
        ])->andReturn(true);

        (new NotifyAnnouncementJob($announcement->id))->handle(app(\App\Services\NoticeAudienceResolver::class), $fcm);
    }
}

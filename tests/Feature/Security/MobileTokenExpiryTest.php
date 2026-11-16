<?php

namespace Tests\Feature\Security;

use App\Models\StudentAttendance\ParentContact;
use App\Models\StudentCredential;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

/** Security audit 2026-11-15: student/parent mobile tokens never expired, so a stolen phone stayed authorised forever. */
class MobileTokenExpiryTest extends TestCase
{
    use RefreshDatabase;

    private function assertExpiresInAbout90Days(): void
    {
        $token = PersonalAccessToken::latest('id')->first();
        $this->assertNotNull($token->expires_at, 'mobile token must carry an expiry');
        $this->assertEqualsWithDelta(90, now()->diffInDays($token->expires_at), 1);
    }

    public function test_parent_login_token_expires_in_90_days(): void
    {
        ParentContact::create(['name' => 'Maria', 'email' => 'maria.parent@gmail.com', 'password' => Hash::make('password123'), 'status' => 'active']);

        $this->postJson(route('mobile.login'), ['email' => 'maria.parent@gmail.com', 'password' => 'password123', 'device_name' => 'Pixel'])->assertOk();

        $this->assertExpiresInAbout90Days();
    }

    public function test_student_login_token_expires_in_90_days(): void
    {
        $studentId = DB::table('students')->insertGetId(['lastname' => 'Aguilera', 'firstname' => 'Nicole', 'batch' => '2029', 'pisaysystemID' => '13-2023-031', 'student_email' => 'n@crc.pshs.edu.ph', 'status' => 'Enrolled']);
        StudentCredential::create(['student_id' => $studentId, 'email' => 'n@crc.pshs.edu.ph', 'password' => Hash::make('password123'), 'status' => 'active']);

        $this->postJson(route('mobile.login'), ['email' => 'n@crc.pshs.edu.ph', 'password' => 'password123', 'device_name' => 'Pixel'])->assertOk();

        $this->assertExpiresInAbout90Days();
    }
}

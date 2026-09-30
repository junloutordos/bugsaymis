<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Socialite\Contracts\Factory as SocialiteFactory;
use Laravel\Socialite\Two\User as SocialiteUser;
use Mockery;
use Tests\TestCase;

class GoogleOAuthLoginTest extends TestCase
{
    use RefreshDatabase;

    private function fakeGoogle(string $email, bool $verified = true): void
    {
        $googleUser = (new SocialiteUser())->map(['id' => '1', 'name' => 'Test Person', 'email' => $email]);
        $googleUser->user = ['email' => $email, 'email_verified' => $verified];

        $provider = Mockery::mock();
        $provider->shouldReceive('user')->andReturn($googleUser);
        $provider->shouldReceive('with')->andReturnSelf();
        $provider->shouldReceive('redirect')->andReturn(redirect('https://accounts.google.com/fake'));

        $factory = Mockery::mock(SocialiteFactory::class);
        $factory->shouldReceive('driver')->with('google')->andReturn($provider);
        $this->app->instance(SocialiteFactory::class, $factory);
    }

    public function test_unverified_popup_endpoint_no_longer_exists(): void
    {
        $user = User::factory()->create(['account_type' => 'employee', 'status' => 'active']);

        $this->postJson('/google/login', ['email' => $user->email, 'name' => 'x', 'uid' => 'y'])
            ->assertStatus(404);

        $this->assertGuest();
    }

    public function test_existing_active_employee_can_sign_in(): void
    {
        $user = User::factory()->create(['email' => 'emp@crc.pshs.edu.ph', 'account_type' => 'employee', 'status' => 'active']);
        $this->fakeGoogle('emp@crc.pshs.edu.ph');

        $this->get(route('auth.google.callback'))->assertRedirect();

        $this->assertAuthenticatedAs($user);
    }

    public function test_unknown_email_is_rejected_and_no_account_is_created(): void
    {
        $this->fakeGoogle('stranger@crc.pshs.edu.ph');

        $this->get(route('auth.google.callback'))->assertRedirect(route('login'));

        $this->assertGuest();
        $this->assertDatabaseMissing('users', ['email' => 'stranger@crc.pshs.edu.ph']);
    }

    public function test_wrong_domain_is_rejected(): void
    {
        User::factory()->create(['email' => 'emp@gmail.com', 'account_type' => 'employee', 'status' => 'active']);
        $this->fakeGoogle('emp@gmail.com');

        $this->get(route('auth.google.callback'))->assertRedirect(route('login'));

        $this->assertGuest();
    }

    public function test_unverified_google_email_is_rejected(): void
    {
        User::factory()->create(['email' => 'emp@crc.pshs.edu.ph', 'account_type' => 'employee', 'status' => 'active']);
        $this->fakeGoogle('emp@crc.pshs.edu.ph', verified: false);

        $this->get(route('auth.google.callback'))->assertRedirect(route('login'));

        $this->assertGuest();
    }

    public function test_student_and_inactive_accounts_are_rejected(): void
    {
        User::factory()->create(['email' => 'stu@crc.pshs.edu.ph', 'account_type' => 'student', 'status' => 'active']);
        $this->fakeGoogle('stu@crc.pshs.edu.ph');
        $this->get(route('auth.google.callback'))->assertRedirect(route('login'));
        $this->assertGuest();

        User::factory()->create(['email' => 'gone@crc.pshs.edu.ph', 'account_type' => 'employee', 'status' => 'inactive']);
        $this->fakeGoogle('gone@crc.pshs.edu.ph');
        $this->get(route('auth.google.callback'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_student_portal_callback_never_touches_main_app_auth(): void
    {
        DB::table('students')->insert([
            'lastname' => 'Dela Cruz', 'firstname' => 'Juan', 'batch' => '2029',
            'pisaysystemID' => '13-2023-064', 'student_email' => 'stu@crc.pshs.edu.ph', 'status' => 'Enrolled',
        ]);
        $this->fakeGoogle('stu@crc.pshs.edu.ph');

        $this->get('/student-portal/auth/google')->assertRedirect();
        $this->get(route('auth.google.callback'))->assertRedirect(route('student-portal.link'));

        $this->assertGuest();
        $this->assertDatabaseMissing('users', ['email' => 'stu@crc.pshs.edu.ph']);
        $this->assertSame('stu@crc.pshs.edu.ph', session('student_portal_google_email'));
    }

    public function test_linked_student_goes_straight_to_dashboard_and_withdrawn_is_blocked(): void
    {
        DB::table('students')->insert([
            'lastname' => 'Dela Cruz', 'firstname' => 'Juan', 'batch' => '2029',
            'pisaysystemID' => '13-2023-064', 'student_email' => 'stu@crc.pshs.edu.ph', 'status' => 'Enrolled',
        ]);
        DB::table('student_google_links')->insert([
            'google_email' => 'stu@crc.pshs.edu.ph', 'pisaysystemID' => '13-2023-064', 'linked_at' => now(),
        ]);
        $this->fakeGoogle('stu@crc.pshs.edu.ph');

        $this->get('/student-portal/auth/google');
        $this->get(route('auth.google.callback'))->assertRedirect(route('student-portal.dashboard'));
        $this->assertSame('13-2023-064', session('student_pisaysystemID'));

        DB::table('students')->where('pisaysystemID', '13-2023-064')->update(['status' => 'Withdrawn']);
        $this->flushSession();
        $this->get('/student-portal/auth/google');
        $this->get(route('auth.google.callback'))->assertRedirect(route('student-portal.login'));
        $this->assertNull(session('student_pisaysystemID'));
    }
}

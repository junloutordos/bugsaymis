<?php

namespace Tests\Feature\HolidayBreak;

use App\Models\Role;
use App\Models\SystemSetting;
use App\Models\User;
use App\Services\HolidayBreak;
use App\Services\Impersonation\ImpersonationService;
use App\Services\SystemSettings;
use Carbon\Carbon;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia;
use Tests\Feature\StudentSignature\Concerns\MakesStudentSignatureFixtures;
use Tests\TestCase;

class HolidayBreakTest extends TestCase
{
    use MakesStudentSignatureFixtures, RefreshDatabase;

    private const ENDS = '2026-12-28T00:00:00+08:00';

    protected function setUp(): void
    {
        parent::setUp();
        config(['opentelemetry.user_context' => false]);
        Mail::fake();
        Carbon::setTestNow('2026-12-25 09:00:00');
        Route::middleware(['web', 'auth'])->match(['get', 'post'], '/__holiday_probe', fn () => response('probe-ok'))->name('holiday_probe_route');
        Route::middleware(['web'])->get('/__holiday_public', fn () => response('public-ok'));
        Route::middleware(['web', 'student.portal'])->get('/student-portal/__probe', fn () => response('student-ok'));
        Route::middleware(['api', 'auth:sanctum'])->get('/api/__holiday_probe', fn () => response()->json(['ok' => true]));
    }

    private function settings(array $values): void
    {
        foreach ($values as $key => $value) {
            SystemSetting::updateOrCreate(['key' => $key], ['value' => $value, 'group' => 'holiday']);
        }
        Cache::flush();
        $this->app->forgetInstance(SystemSettings::class);
        $this->app->forgetInstance(HolidayBreak::class);
    }

    private function on(array $extra = []): void
    {
        $this->settings(array_merge(['holiday.enabled' => true, 'holiday.ends_at' => self::ENDS], $extra));
    }

    private function user(string $role = 'Staff'): User
    {
        $user = User::factory()->create(['account_type' => 'employee', 'status' => 'active']);
        $user->roles()->attach(Role::firstOrCreate(['name' => $role])->id);

        return $user->fresh();
    }

    private function act(User $user): self
    {
        return $this->actingAs($user)->withSession(['mfa_verified_at' => now()->toIso8601String(), 'mfa_fresh_at' => now()->toIso8601String()]);
    }

    private function asStudent(): self
    {
        $student = $this->makeSigStudent();
        \DB::table('students')->where('id', $student->id)->update(['status' => 'Enrolled']);

        return $this->withSession(['student_pisaysystemID' => $student->pisaysystemID, 'student_name' => 'Cruz, Ana', 'student_grade_level' => 8]);
    }

    public function test_off_by_default(): void
    {
        $this->act($this->user())->get('/__holiday_probe')->assertOk()->assertSee('probe-ok');
        $this->assertFalse(app(HolidayBreak::class)->active());
    }

    public function test_staff_are_sent_to_the_greeting_which_is_a_200(): void
    {
        $this->on();
        $user = $this->user();
        $user->forceFill(['nickname' => 'Jun'])->save();

        $this->act($user)->get('/__holiday_probe')->assertRedirect(route('holiday.show'));
        $this->act($user)->get(route('holiday.show'))->assertOk()->assertInertia(fn (AssertableInertia $p) => $p
            ->component('Holiday/Greeting')->where('canSkip', false)->where('portal', 'staff')->where('name', 'Jun')
            ->where('endsAt', Carbon::parse(self::ENDS)->toIso8601String()));
        $this->act($user)->post(route('holiday.continue'))->assertForbidden();
        $this->act($user)->get('/__holiday_probe')->assertRedirect(route('holiday.show'));
    }

    public function test_background_calls_get_a_readable_answer(): void
    {
        $this->on();
        $user = $this->user();

        $this->act($user)->postJson('/__holiday_probe')->assertForbidden()
            ->assertJson(['holiday_break' => true, 'redirect' => route('holiday.show')]);
        $this->act($user)->withHeaders(['X-Inertia' => 'true'])->post('/__holiday_probe')
            ->assertStatus(409)->assertHeader('X-Inertia-Location', route('holiday.show'));
    }

    public function test_administrator_sees_it_once_then_returns_to_the_page_they_wanted(): void
    {
        $this->on();
        $admin = $this->user('Administrator');

        // Background calls of an administrator are never blocked.
        $this->act($admin)->postJson('/__holiday_probe')->assertOk();
        $this->get('/__holiday_probe')->assertRedirect(route('holiday.show'));
        $this->get(route('holiday.show'))->assertInertia(fn (AssertableInertia $p) => $p->where('canSkip', true));
        $this->post(route('holiday.continue'))->assertRedirect(url('/__holiday_probe'));
        $this->get('/__holiday_probe')->assertOk();
    }

    public function test_settings_stay_reachable_for_an_administrator_and_allowed_users_can_skip(): void
    {
        $nurse = $this->user();
        $this->on(['holiday.bypass_user_ids' => [$nurse->id]]);

        $this->act($this->user('Administrator'))->get('/admin/settings')->assertOk();
        $this->flushSession();
        $this->act($nurse)->post(route('holiday.continue'));
        $this->get('/__holiday_probe')->assertOk();
    }

    public function test_view_as_is_not_interrupted(): void
    {
        $this->on();
        $admin = $this->user('Administrator');

        $this->act($this->user())->withSession([
            ImpersonationService::KEY_IMPERSONATOR => $admin->id, ImpersonationService::KEY_STARTED_AT => now()->toIso8601String(),
            ImpersonationService::KEY_KIND => ImpersonationService::KIND_EMPLOYEE,
        ])->get('/__holiday_probe')->assertOk();
    }

    public function test_student_portal_is_gated_and_shows_the_student_page(): void
    {
        $this->on();

        $this->asStudent()->get('/student-portal/__probe')->assertRedirect(route('student-portal.holiday.show'));
        $this->get(route('student-portal.holiday.show'))->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p->where('portal', 'student')->where('canSkip', false)->where('name', 'Ana'));
    }

    public function test_sos_works_for_staff_and_students(): void
    {
        $this->on();

        // 422 = the SOS controller itself answered (no alert type was sent).
        $this->act($this->user())->postJson(route('sos.trigger'))->assertStatus(422);
        $this->flushSession();
        auth()->logout();
        $this->asStudent()->postJson(route('student-portal.sos.trigger'))->assertStatus(422);
    }

    public function test_public_pages_login_health_and_api_are_untouched(): void
    {
        $this->on();
        $token = $this->user()->createToken('t')->plainTextToken;

        $this->get('/login')->assertOk();
        $this->get('/health')->assertOk();
        $this->get('/__holiday_public')->assertOk();
        $this->get('/student-portal/login')->assertOk();
        $this->withToken($token)->getJson('/api/__holiday_probe')->assertOk();
    }

    public function test_sign_out_works(): void
    {
        $this->on();
        $this->act($this->user())->post(route('logout'))->assertRedirect('/');
        $this->assertGuest();
    }

    public function test_window_rules(): void
    {
        $this->on(['holiday.starts_at' => '2026-12-25T10:00:00+08:00']);
        $this->assertFalse(app(HolidayBreak::class)->active());
        Carbon::setTestNow('2026-12-25 10:00:00');
        $this->assertTrue(app(HolidayBreak::class)->active());
        Carbon::setTestNow('2026-12-28 00:00:00');
        $this->assertFalse(app(HolidayBreak::class)->active());

        // No end, or an unreadable one, must never lock people out.
        Carbon::setTestNow('2026-12-25 11:00:00');
        $this->on(['holiday.ends_at' => null]);
        $this->assertFalse(app(HolidayBreak::class)->active());
        $this->on(['holiday.ends_at' => 'soon']);
        $this->assertFalse(app(HolidayBreak::class)->active());
    }

    public function test_greeting_opens_atlas_once_the_break_is_over(): void
    {
        $this->on();
        Carbon::setTestNow('2026-12-28 00:00:01');
        $this->act($this->user())->get(route('holiday.show'))->assertRedirect(route('dashboard'));
        $this->get('/__holiday_probe')->assertOk();
    }

    public function test_work_reminders_pause_and_dtr_lock_waits_one_working_day(): void
    {
        $this->on();
        $this->assertFalse($this->runs('approvals:email-pending'));
        $this->assertFalse($this->runs('digests:dispatch'));
        $this->assertFalse($this->runs('dtr:submission-reminders'));
        $this->assertFalse($this->runs('dtr:submissions:auto-lock'));
        $this->assertTrue($this->runs('sos:process-escalations'));
        $this->assertTrue($this->runs('errors:alert'));

        Carbon::setTestNow('2026-12-28 06:55:00');
        $this->assertTrue($this->runs('approvals:email-pending'));
        $this->assertFalse($this->runs('dtr:submissions:auto-lock'));
        Carbon::setTestNow('2026-12-29 06:55:00');
        $this->assertTrue($this->runs('dtr:submissions:auto-lock'));
    }

    public function test_dtr_lock_is_normal_when_no_break_was_switched_on(): void
    {
        Carbon::setTestNow('2026-12-28 06:55:00');
        $this->assertTrue($this->runs('dtr:submissions:auto-lock'));
    }

    public function test_settings_tab_saves_and_the_bar_shows_for_administrators_only(): void
    {
        $admin = $this->user('Administrator');
        $this->act($admin)->putJson('/admin/settings/holiday', ['holiday.enabled' => true, 'holiday.ends_at' => self::ENDS])
            ->assertOk()->assertJsonPath('group.key', 'holiday');
        $this->post(route('holiday.continue'));
        $this->get('/admin/settings')->assertInertia(fn (AssertableInertia $p) => $p->where('holidayBreak.settings', true));

        $this->settings(['holiday.enabled' => false]);
        $this->get('/admin/settings')->assertInertia(fn (AssertableInertia $p) => $p->where('holidayBreak', null));
    }

    private function runs(string $command): bool
    {
        $events = collect($this->app->make(Schedule::class)->events())->filter(fn ($e) => str_contains((string) $e->command, $command));
        $this->assertNotEmpty($events, "{$command} is not scheduled");

        return $events->every(fn ($e) => $e->filtersPass($this->app));
    }
}

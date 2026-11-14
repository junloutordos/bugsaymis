<?php

namespace Tests\Feature\Impersonation;

use App\Models\AuditLog;
use App\Models\Role;
use App\Models\StudentAuditLog;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\AuditLogPresenter;
use App\Services\Impersonation\ImpersonationService;
use App\Services\StudentAuditLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

class AuditStampingTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $target;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['name' => 'Ada Admin']);
        $this->admin->roles()->attach(Role::firstOrCreate(['name' => 'Administrator'])->id);
        $this->target = User::factory()->create();
        $this->target->roles()->attach(Role::firstOrCreate(['name' => 'Staff'])->id);
    }

    private function req(): Request
    {
        $request = Request::create('/');
        $request->setLaravelSession($this->app['session.store']);
        $this->app->instance('request', $request);

        return $request;
    }

    public function test_rows_written_while_impersonating_name_the_admin(): void
    {
        $request = $this->req();
        Auth::login($this->admin);
        app(ImpersonationService::class)->start($this->admin, $this->target, 'ERR-0199 repro', $request);

        $log = AuditLogger::log(['action' => 'edit']);

        $this->assertSame($this->target->id, (int) $log->user_id);
        $this->assertSame($this->admin->id, (int) $log->impersonator_id);
    }

    public function test_rows_outside_impersonation_have_no_impersonator(): void
    {
        $this->req();
        Auth::login($this->admin);

        $this->assertNull(AuditLogger::log(['action' => 'edit'])->impersonator_id);
    }

    public function test_console_and_job_context_without_a_session_does_not_break_logging(): void
    {
        $this->app->instance('request', Request::create('/'));

        $this->assertNull(AuditLogger::log(['action' => 'edit'])->impersonator_id);
    }

    public function test_student_portal_rows_are_stamped_when_an_admin_is_viewing_as_the_student(): void
    {
        $request = $this->req();
        $request->session()->put(['student_pisaysystemID' => '2026-0001', 'student_name' => 'DELA CRUZ, JUAN', 'student_impersonated_by' => $this->admin->id]);

        $log = StudentAuditLogger::log(['action' => 'profile.save', 'category' => 'write'], $request);

        $this->assertInstanceOf(StudentAuditLog::class, $log);
        $this->assertSame($this->admin->id, (int) $log->impersonator_id);
    }

    public function test_student_rows_without_impersonation_are_not_stamped(): void
    {
        $request = $this->req();
        $request->session()->put(['student_pisaysystemID' => '2026-0001', 'student_name' => 'DELA CRUZ, JUAN']);

        $this->assertNull(StudentAuditLogger::log(['action' => 'profile.save', 'category' => 'write'], $request)->impersonator_id);
    }

    public function test_presenter_reads_plainly_and_names_who_did_it(): void
    {
        $phrases = [
            'impersonation.started' => 'Started viewing as another user',
            'impersonation.ended' => 'Stopped viewing as another user',
            'impersonation.expired' => 'A "view as" session reached its time limit',
            'impersonation.blocked' => 'Was stopped from doing something not allowed while viewing as another user',
            'impersonation.rehearsal' => 'Tried a signing action in rehearsal (nothing was saved)',
        ];

        foreach ($phrases as $code => $expected) {
            $log = AuditLog::create(['user_id' => $this->target->id, 'impersonator_id' => $this->admin->id, 'action' => $code]);
            $row = app(AuditLogPresenter::class)->present($log->load(['user', 'impersonator']));

            $this->assertSame($expected, $row['what'], $code);
            $this->assertSame('impersonation', $row['category'], $code);
            $this->assertSame('Ada Admin', $row['impersonator']);
        }
    }

    public function test_presenter_reports_no_impersonator_for_ordinary_rows(): void
    {
        $log = AuditLog::create(['user_id' => $this->target->id, 'action' => 'edit']);

        $this->assertNull(app(AuditLogPresenter::class)->present($log->load(['user', 'impersonator']))['impersonator']);
    }
}

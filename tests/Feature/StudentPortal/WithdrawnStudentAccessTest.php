<?php

namespace Tests\Feature\StudentPortal;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class WithdrawnStudentAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_web_portal_session_is_rejected_once_the_student_is_withdrawn(): void
    {
        DB::table('students')->insert([
            'lastname' => 'Reyes', 'firstname' => 'Ana', 'pisaysystemID' => 'PSHS-001', 'sex' => 'Female', 'status' => 'Withdrawn',
        ]);

        $this->withSession(['student_pisaysystemID' => 'PSHS-001'])
            ->get(route('student-portal.dashboard'))
            ->assertRedirect(route('student-portal.login'));
    }

    public function test_web_portal_middleware_lets_an_active_student_through(): void
    {
        // Tested directly against the middleware (not the real dashboard route) —
        // the dashboard delegates to PortalDashboardService, which needs a much
        // bigger fixture (school year, grades, etc.) to render successfully, and
        // none of that is relevant to what this middleware itself is responsible
        // for. The "blocked" test above safely goes through the real route
        // instead, because the middleware short-circuits with a redirect before
        // ever reaching the controller.
        DB::table('students')->insert([
            'lastname' => 'Cruz', 'firstname' => 'Ben', 'pisaysystemID' => 'PSHS-002', 'sex' => 'Male', 'status' => 'Enrolled',
        ]);

        $request = \Illuminate\Http\Request::create('/student-portal/dashboard', 'GET');
        $request->setLaravelSession($this->app['session']->driver());
        $request->session()->put('student_pisaysystemID', 'PSHS-002');

        $middleware = new \App\Http\Middleware\StudentPortalMiddleware();
        $response = $middleware->handle($request, fn () => new \Illuminate\Http\Response('ok'));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('ok', $response->getContent());
    }

    public function test_mobile_token_is_rejected_once_the_student_is_withdrawn(): void
    {
        $studentId = DB::table('students')->insertGetId([
            'lastname' => 'Reyes', 'firstname' => 'Ana', 'sex' => 'Female', 'status' => 'Withdrawn',
        ]);

        Sanctum::actingAs(\App\Models\Student::find($studentId), ['mobile']);

        $this->getJson(route('mobile.notices.pending'))->assertForbidden();
    }

    public function test_mobile_token_still_works_for_an_active_student(): void
    {
        $studentId = DB::table('students')->insertGetId([
            'lastname' => 'Cruz', 'firstname' => 'Ben', 'sex' => 'Male', 'status' => 'Enrolled',
        ]);

        Sanctum::actingAs(\App\Models\Student::find($studentId), ['mobile']);

        $this->getJson(route('mobile.notices.pending'))->assertOk();
    }
}

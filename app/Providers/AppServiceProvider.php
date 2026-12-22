<?php

namespace App\Providers;

use App\Events\AttendanceScanEvent;
use App\Listeners\StudentAttendance\NotifyParentsOnScan;
use App\Models\Application;
use App\Models\JobItem;
use App\Models\Placement;
use App\Models\User;
use App\Models\WFHAccomplishment;
use App\Models\WFHAttendance;
use App\Models\PPMP\Ppmp;
use App\Policies\PpmpPolicy;
use App\Policies\Recruitment\ApplicationPolicy;
use App\Policies\Recruitment\JobItemPolicy;
use App\Policies\Recruitment\PlacementPolicy;
use App\Policies\WFHAccomplishmentPolicy;
use App\Policies\WFHAttendancePolicy;
use App\Services\Atlas\Dyna\DynaToolRegistry;
use App\Services\Atlas\Dyna\Tools\GetHeadcountTool;
use App\Services\Atlas\Dyna\Tools\GetLeaveTrendsTool;
use App\Services\Atlas\Dyna\Tools\GetPerformanceStatsTool;
use App\Services\Atlas\Dyna\Tools\GetRequestsStatsTool;
use App\Services\Atlas\Dyna\Tools\GetSatisfactionStatsTool;
use App\Services\Atlas\Dyna\Tools\GetAcademicsStatsTool;
use App\Services\Atlas\Dyna\Tools\GetRecruitmentStatsTool;
use App\Services\Atlas\Dyna\Tools\GetFinanceStatsTool;
use App\Services\Atlas\Dyna\Tools\GetOperationsStatsTool;
use App\Services\Atlas\Dyna\Tools\GetAttentionItemsTool;
use App\Services\Atlas\Dyna\Tools\GetDivisionScorecardTool;
use App\Services\Atlas\Dyna\Tools\GetFacultyLoadDistributionTool;
use App\Services\Atlas\Dyna\Tools\GetClassRecordComplianceTool;
use App\Services\Atlas\Dyna\Tools\GetTeacherAttendanceStatsTool;
use App\Services\Atlas\Dyna\Tools\GetEnrollmentStatusBreakdownTool;
use App\Services\Atlas\Dyna\Tools\GetGateAttendanceTrendTool;
use App\Services\Atlas\Dyna\Tools\GetLibraryStatsTool;
use App\Services\Atlas\Dyna\Tools\GetCompetitionsStatsTool;
use App\Services\Atlas\Dyna\Tools\GetDisciplineCaseStatsTool;
use App\Services\Atlas\Dyna\Tools\GetHomeroomAttendanceSummaryTool;
use App\Services\Atlas\Dyna\Tools\GetEmployeeInfoTool;
use App\Services\Atlas\Dyna\Tools\GetStudentInfoTool;
use App\Services\Atlas\Dyna\Tools\GetClassScheduleTool;
use App\Services\Atlas\Dyna\Tools\GetEmployeeFullProfileTool;
use App\Services\Atlas\Dyna\Tools\GetStudentFullProfileTool;
use App\Services\Atlas\Dyna\Tools\SearchHelpTool;
use App\Services\Atlas\Dyna\Tools\ExplainModuleTool;
use App\Services\Atlas\Dyna\Tools\NavigateToPageTool;
use App\Services\Atlas\Dyna\Tools\CommentOnSoftwareRequestTool;
use App\Services\Atlas\Dyna\Tools\CreateReminderTool;
use App\Services\Atlas\Dyna\Tools\FileSoftwareRequestTool;
use App\Services\Atlas\Dyna\Tools\GetAttendanceMonitoringTool;
use App\Services\Atlas\Dyna\Tools\DescribeDataTool;
use App\Services\Atlas\Dyna\Tools\GetClassRecordsTool;
use App\Services\Atlas\Dyna\Tools\QueryDataTool;
use App\Services\Atlas\Dyna\Tools\GetDocumentsTool;
use App\Services\Atlas\Dyna\Tools\GetFacultyLoadsTool;
use App\Services\Atlas\Dyna\Tools\GetStudentAttendanceTool;
use App\Services\Atlas\Dyna\Tools\GetOnlinePunchMonitoringTool;
use App\Services\Atlas\Dyna\Tools\GetGatePassesTool;
use App\Services\Atlas\Dyna\Tools\GetLeaveApplicationsTool;
use App\Services\Atlas\Dyna\Tools\GetLeaveCreditsTool;
use App\Services\Atlas\Dyna\Tools\GetMyWatTool;
use App\Services\Atlas\Dyna\Tools\GetWhoIsOnLeaveTool;
use App\Services\Atlas\Dyna\Tools\GetWatPlottingMonitorTool;
use App\Services\Atlas\Dyna\Tools\GetWatStatusTool;
use App\Services\Atlas\Dyna\Tools\GetWfhMonitoringTool;
use App\Services\Atlas\Dyna\Tools\GetDtrSummaryTool;
use App\Services\Atlas\Dyna\Tools\GetErrorReportsTool;
use App\Services\Atlas\Dyna\Tools\GetModuleRecordsTool;
use App\Services\Atlas\Dyna\Tools\GetMyPayslipsTool;
use App\Services\Atlas\Dyna\Tools\GetMySalnStatusTool;
use App\Services\Atlas\Dyna\Tools\GetSoftwareRequestsTool;
use App\Services\Atlas\Dyna\Tools\UpdateErrorReportTool;
use App\Services\Atlas\Dyna\Tools\UpdateSoftwareRequestStatusTool;
use App\Services\Atlas\Dyna\Tools\PrepareLeaveApplicationTool;
use App\Services\Atlas\Dyna\Tools\GetMyLeaveCreditsTool;
use App\Services\Atlas\Dyna\Tools\GetMyLeaveApplicationsTool;
use App\Services\Atlas\Dyna\Tools\GetMyDtrSummaryTool;
use App\Services\Atlas\Dyna\Tools\GetMyApprovalsTool;
use App\Services\Atlas\Dyna\Tools\GetMyRequestsTool;
use App\Services\Atlas\Dyna\Tools\GetMyIpcrStatusTool;
use App\Services\Atlas\Dyna\Tools\FindReportTool;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\Facades\Event;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use App\Services\AuditLogger;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(\App\Services\Signature\SignatureEventRecorder::class);

        // Per-request cache of "who covers whom" — flushed on create/end; a new app instance starts empty.
        $this->app->singleton(\App\Services\Rbac\DelegationService::class);
        $this->app->singleton(\App\Services\SystemSettings::class);
        $this->app->singleton(\App\Services\Atlas\Usage\UsageBuffer::class, fn () => $this->app->runningUnitTests()
            ? new \App\Services\Atlas\Usage\ArrayUsageBuffer()
            : new \App\Services\Atlas\Usage\RedisUsageBuffer());
        $this->app->singleton(\App\Services\Atlas\LiveAccess\PresenceStore::class, fn () => $this->app->runningUnitTests()
            ? new \App\Services\Atlas\LiveAccess\ArrayPresenceStore()
            : new \App\Services\Atlas\LiveAccess\RedisPresenceStore());
        // One instance per request: it carries the "this request was a signing Rehearsal" flag.
        $this->app->singleton(\App\Services\Impersonation\ImpersonationService::class);
        $this->app->singleton(\App\Services\ClassRecord\CoordinatorScopeService::class);

        // DynaToolRegistry takes an array of DynaTool instances — the container can't
        // auto-wire an array constructor param by type-hint alone, so it needs an
        // explicit binding listing every registered Dyna tool.
        // One instance per request: the orchestrator tells it which chat an action belongs to, and the action tools reuse it.
        $this->app->singleton(\App\Services\Atlas\Dyna\Actions\DynaActionService::class);
        $this->app->singleton(DynaToolRegistry::class, function ($app) {
            return new DynaToolRegistry([
                $app->make(GetHeadcountTool::class),
                $app->make(GetLeaveTrendsTool::class),
                $app->make(GetPerformanceStatsTool::class),
                $app->make(GetRequestsStatsTool::class),
                $app->make(GetSatisfactionStatsTool::class),
                $app->make(GetAcademicsStatsTool::class),
                $app->make(GetRecruitmentStatsTool::class),
                $app->make(GetFinanceStatsTool::class),
                $app->make(GetOperationsStatsTool::class),
                $app->make(GetAttentionItemsTool::class),
                $app->make(GetDivisionScorecardTool::class),
                $app->make(GetFacultyLoadDistributionTool::class),
                $app->make(GetClassRecordComplianceTool::class),
                $app->make(GetTeacherAttendanceStatsTool::class),
                $app->make(GetEnrollmentStatusBreakdownTool::class),
                $app->make(GetGateAttendanceTrendTool::class),
                $app->make(GetLibraryStatsTool::class),
                $app->make(GetCompetitionsStatsTool::class),
                $app->make(GetDisciplineCaseStatsTool::class),
                $app->make(GetHomeroomAttendanceSummaryTool::class),
                $app->make(GetEmployeeInfoTool::class),
                $app->make(GetStudentInfoTool::class),
                $app->make(GetClassScheduleTool::class),
                $app->make(GetEmployeeFullProfileTool::class),
                $app->make(GetStudentFullProfileTool::class),
                $app->make(SearchHelpTool::class),
                $app->make(ExplainModuleTool::class),
                $app->make(NavigateToPageTool::class),
                $app->make(CreateReminderTool::class),
                $app->make(PrepareLeaveApplicationTool::class),
                $app->make(GetMyLeaveCreditsTool::class),
                $app->make(GetMyLeaveApplicationsTool::class),
                $app->make(GetMyDtrSummaryTool::class),
                $app->make(GetMyApprovalsTool::class),
                $app->make(GetMyRequestsTool::class),
                $app->make(GetMyIpcrStatusTool::class),
                $app->make(FindReportTool::class),
                $app->make(GetSoftwareRequestsTool::class),
                $app->make(FileSoftwareRequestTool::class),
                $app->make(CommentOnSoftwareRequestTool::class),
                $app->make(UpdateSoftwareRequestStatusTool::class),
                $app->make(GetAttendanceMonitoringTool::class),
                $app->make(GetDocumentsTool::class),
                $app->make(GetClassRecordsTool::class),
                $app->make(DescribeDataTool::class),
                $app->make(QueryDataTool::class),
                $app->make(GetStudentAttendanceTool::class),
                $app->make(GetFacultyLoadsTool::class),
                $app->make(GetWfhMonitoringTool::class),
                $app->make(GetWatPlottingMonitorTool::class),
                $app->make(GetWatStatusTool::class),
                $app->make(GetMyWatTool::class),
                $app->make(GetLeaveApplicationsTool::class),
                $app->make(GetLeaveCreditsTool::class),
                $app->make(GetWhoIsOnLeaveTool::class),
                $app->make(GetGatePassesTool::class),
                $app->make(GetOnlinePunchMonitoringTool::class),
                $app->make(GetDtrSummaryTool::class),
                $app->make(GetMyPayslipsTool::class),
                $app->make(GetModuleRecordsTool::class),
                $app->make(GetMySalnStatusTool::class),
                $app->make(GetErrorReportsTool::class),
                $app->make(UpdateErrorReportTool::class),
            ]);
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        \App\Support\LazyLoadingGuard::register();

        // A PIN-gated action with no signature record is written once the response shows it went through.
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Foundation\Http\Events\RequestHandled::class, function ($event) {
            $failed = $event->response->getStatusCode() >= 400
                || ($event->request->hasSession() && ($event->request->session()->has('errors') || $event->request->session()->has('error')));
            app(\App\Services\Signature\SignatureEventRecorder::class)->flush(! $failed);
        });
        \Illuminate\Support\Facades\Queue::after(fn () => app(\App\Services\Signature\SignatureEventRecorder::class)->flush());

        \App\Models\DigitalSignature::observe(\App\Observers\DigitalSignatureObserver::class);
        \App\Models\ApprovalSnapshot::observe(\App\Observers\ApprovalSnapshotObserver::class);
        // Any logout (including ones that never invalidate the session) ends a "view as" session with it.
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Auth\Events\Logout::class,
            fn () => app(\App\Services\Impersonation\ImpersonationService::class)->forgetKeys());

        // Signing out takes the person off the WatchTower live map straight away.
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Auth\Events\Logout::class, function () {
            try {
                app(\App\Services\Atlas\LiveAccess\PresenceRecorder::class)->forget(request());
            } catch (\Throwable) {
            }
        });

        // Signing out ends any voice session the person left open (the microphone page is not reloaded on logout).
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Auth\Events\Logout::class,
            fn ($e) => $e->user instanceof \App\Models\User ? app(\App\Services\Atlas\Dyna\DynaVoiceTokens::class)->endSessionsFor($e->user) : null);

        // Mail is held back while an Administrator views as someone — and so is mail queued by such a session
        // and run later by the worker (the payload carries the flag; the worker has no session of its own).
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Mail\Events\MessageSending::class, \App\Listeners\SuppressMailWhileImpersonating::class);
        // Global kill switch (System Settings > Notifications): drops all outgoing email, fail-open if the setting is unreadable.
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Mail\Events\MessageSending::class, \App\Listeners\BlockMailWhenDisabled::class);
        \Illuminate\Support\Facades\Queue::createPayloadUsing(
            fn () => app(\App\Services\Impersonation\ImpersonationService::class)->shouldSuppressMail()
                ? ['impersonation_suppress' => true, 'impersonation_session_id' => app(\App\Services\Impersonation\ImpersonationService::class)->sessionIdForMail()]
                : []
        );
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Queue\Events\JobProcessing::class,
            fn ($e) => app(\App\Services\Impersonation\ImpersonationService::class)->suppressMailForJob((bool) ($e->job->payload()['impersonation_suppress'] ?? false), $e->job->payload()['impersonation_session_id'] ?? null));
        \Illuminate\Support\Facades\Event::listen(
            [\Illuminate\Queue\Events\JobProcessed::class, \Illuminate\Queue\Events\JobFailed::class, \Illuminate\Queue\Events\JobExceptionOccurred::class],
            fn () => app(\App\Services\Impersonation\ImpersonationService::class)->suppressMailForJob(false));

        \Illuminate\Support\Facades\Gate::policy(\App\Models\Meetings\Meeting::class, \App\Policies\MeetingPolicy::class);

        // ── Password Policy ───────────────────────────────────────────────────
        // Enforce: min 10 chars, at least 1 letter, 1 number, 1 symbol
        Password::defaults(fn () =>
            Password::min(10)
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
        );

        // ── WFH Policies ──────────────────────────────────────────────────────
        Gate::policy(WFHAttendance::class, WFHAttendancePolicy::class);
        Gate::policy(WFHAccomplishment::class, WFHAccomplishmentPolicy::class);

        // ── Recruitment Policies ───────────────────────────────────────────────
        Gate::policy(Ppmp::class, PpmpPolicy::class);
        Gate::policy(JobItem::class, JobItemPolicy::class);
        Gate::policy(Application::class, ApplicationPolicy::class);
        Gate::policy(Placement::class, PlacementPolicy::class);

        // ── Dynamic permission gates ───────────────────────────────────────────
        // SuperAdmins bypass all checks. For everyone else, any ability that
        // matches a permission name in the DB is resolved via the user's
        // permission cache — no per-permission gate registration needed.
        // Policies registered above still run for their respective models.
        Gate::before(function (User $user, string $ability) {
            if ($user->isSuperAdmin()) return true;
            if ($user->hasPermission($ability)) return true;
            return null; // fall through to policies
        });

        // manage-students is Administrator-only and not a named DB permission
        Gate::define('manage-students', fn (User $user) => $user->isSuperAdmin());

        // Google sign-in. Keyed per IP, but a campus shares one public IP and whole classes
        // sign in together, so the old 20/min locked students out. Google verifies the account.
        RateLimiter::for('google-oauth', fn (Request $request) => Limit::perMinute(600)->by($request->ip()));

        // Student Portal signature actions: keyed by the signed-in student, never by IP — students share the campus NAT.
        // Named on purpose: numeric throttles share one counter per address, biometric push included.
        RateLimiter::for('rc-view', fn (Request $request) => Limit::perMinute(120)->by('rc-view|'.$request->ip()));
        RateLimiter::for('rc-display', fn (Request $request) => Limit::perMinute(120)->by('rc-display|'.$request->route('key').'|'.$request->ip()));
        // Many phones on the campus Wi-Fi share one address, so a ticket is limited by itself.
        RateLimiter::for('rc-join', fn (Request $request) => Limit::perMinute(120)->by('rc-join|'.$request->ip()));
        RateLimiter::for('rc-ticket', fn (Request $request) => Limit::perMinute(60)->by('rc-ticket|'.$request->route('token').'|'.$request->ip()));
        RateLimiter::for('rc-code', fn (Request $request) => Limit::perMinute(5)->by('rc-code|'.$request->ip()));
        RateLimiter::for('rc-submit', fn (Request $request) => Limit::perMinute(10)->by('rc-submit|'.$request->ip()));
        RateLimiter::for('student-signature', fn (Request $request) => Limit::perMinute(12)->by('student-signature|'.($request->session()->get('student_pisaysystemID') ?: $request->ip())));
        RateLimiter::for('student-signature-api', fn (Request $request) => Limit::perMinute(12)->by('student-signature-api|'.($request->user()?->getAuthIdentifier() ?: $request->ip())));
        RateLimiter::for('student-signature-lock', fn (Request $request) => Limit::perMinute(30)->by('student-signature-lock|'.$request->ip()));

        RateLimiter::for('student-attendance-scan', function (Request $request) {
            $deviceToken = $request->cookie(\App\Http\Middleware\EnsureStudentAttendanceDevice::COOKIE, 'unpaired');

            return Limit::perMinute(120)->by($request->user()?->id.'|'.hash('sha256', $deviceToken));
        });

        RateLimiter::for('student-attendance-directory', function (Request $request) {
            $deviceToken = $request->cookie(\App\Http\Middleware\EnsureStudentAttendanceDevice::COOKIE, 'unpaired');
            $operatorId = $request->session()->get(\App\Services\StudentAttendance\KioskAccessService::OPERATOR_ID)
                ?? $request->user()?->id
                ?? 'locked';

            return Limit::perMinute(45)->by($operatorId.'|'.hash('sha256', $deviceToken));
        });

        RateLimiter::for('student-attendance-contact-reveal', function (Request $request) {
            $deviceToken = $request->cookie(\App\Http\Middleware\EnsureStudentAttendanceDevice::COOKIE, 'unpaired');
            $operatorId = $request->session()->get(\App\Services\StudentAttendance\KioskAccessService::OPERATOR_ID)
                ?? $request->user()?->id
                ?? 'locked';

            return Limit::perMinute(15)->by($operatorId.'|'.hash('sha256', $deviceToken));
        });

        // ── Student Attendance: notify parents on each gate scan ───────────────
        Event::listen(AttendanceScanEvent::class, NotifyParentsOnScan::class);

        // ── Mail: inline <style> rules so Gmail/Outlook render the Atlas layout ─
        Event::listen(\Illuminate\Queue\Events\JobProcessing::class, \App\Mail\Support\FreshSmtpConnectionPerJob::class);
        Event::listen(\Illuminate\Mail\Events\MessageSending::class, \App\Mail\Support\SkipSuppressedRecipients::class);
        Event::listen(\Illuminate\Mail\Events\MessageSending::class, \App\Mail\Support\EmbedAtlasLogo::class);
        Event::listen(\Illuminate\Mail\Events\MessageSending::class, \App\Mail\Support\InlineEmailCss::class);

        Vite::prefetch(concurrency: 3);

        // Cloudflare Rocket Loader rewrites script types and only restores them via an injected loader.
        // On very large HTML it rewrites but never injects the loader, leaving the app blank. Opt out.
        Vite::useScriptTagAttributes(['data-cfasync' => 'false']);

        // Ensure preload tags for CSS use the correct `as` attribute so browsers
        // don't warn about preloaded stylesheets that are not used immediately.
        Vite::usePreloadTagAttributes(function ($src, $url, $chunk, $manifest) {
            if (str_ends_with($url, '.css')) {
                return ['as' => 'style'];
            }

            return [];
        });

        // Listen to Eloquent model events globally and record audit logs.
        Event::listen('eloquent.created: *', function ($eventName, $payload) {
            $model = $payload[0] ?? null;
            if ($model
                && ! ($model instanceof \App\Models\AuditLog)
                && ! ($model instanceof \App\Models\StudentAttendance\StudentAttendanceLog)
                && ! ($model instanceof \App\Models\StudentAttendance\StudentAttendanceDevice)
                && ! ($model instanceof \App\Models\StudentAttendance\StudentAttendanceKioskOperator)
                && ! ($model instanceof \App\Models\StudentAttendance\StudentAttendanceKioskAccessLog)
                && ! ($model instanceof \App\Models\StudentAuditLog)) {
                AuditLogger::logModelEvent($model, 'created');
            }
        });

        Event::listen('eloquent.updated: *', function ($eventName, $payload) {
            $model = $payload[0] ?? null;
            if ($model
                && ! ($model instanceof \App\Models\AuditLog)
                && ! ($model instanceof \App\Models\StudentAttendance\StudentAttendanceLog)
                && ! ($model instanceof \App\Models\StudentAttendance\StudentAttendanceDevice)
                && ! ($model instanceof \App\Models\StudentAttendance\StudentAttendanceKioskOperator)
                && ! ($model instanceof \App\Models\StudentAttendance\StudentAttendanceKioskAccessLog)
                && ! ($model instanceof \App\Models\StudentAuditLog)) {
                AuditLogger::logModelEvent($model, 'updated');
            }
        });

        Event::listen('eloquent.deleted: *', function ($eventName, $payload) {
            $model = $payload[0] ?? null;
            if ($model
                && ! ($model instanceof \App\Models\AuditLog)
                && ! ($model instanceof \App\Models\StudentAttendance\StudentAttendanceLog)
                && ! ($model instanceof \App\Models\StudentAttendance\StudentAttendanceDevice)
                && ! ($model instanceof \App\Models\StudentAttendance\StudentAttendanceKioskOperator)
                && ! ($model instanceof \App\Models\StudentAttendance\StudentAttendanceKioskAccessLog)
                && ! ($model instanceof \App\Models\StudentAuditLog)) {
                AuditLogger::logModelEvent($model, 'deleted');
            }
        });

        // Authentication events
        Event::listen(Login::class, function (Login $event) {
            AuditLogger::log([
                'action' => 'login',
                'auditable_type' => get_class($event->user),
                'auditable_id' => $event->user->getKey(),
            ]);
        });

        Event::listen(Logout::class, function (Logout $event) {
            AuditLogger::log([
                'action' => 'logout',
                'auditable_type' => $event->user ? get_class($event->user) : null,
                'auditable_id' => $event->user ? $event->user->getKey() : null,
            ]);
        });
    }
}

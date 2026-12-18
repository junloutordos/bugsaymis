<?php

use App\Http\Controllers\Api\SesWebhookController;
use App\Http\Controllers\StudentAttendance\Api\AdmissionSlipApiController;
use App\Http\Controllers\StudentAttendance\Api\AttendanceApiController;
use App\Http\Controllers\StudentAttendance\Api\AuthController;
use App\Http\Controllers\StudentAttendance\Api\GoogleAuthController;
use App\Http\Controllers\StudentAttendance\Api\GradeApiController;
use App\Http\Controllers\StudentAttendance\Api\LinkRequestController;
use App\Http\Controllers\StudentAttendance\Api\RegisterController;
use App\Http\Controllers\StudentAttendance\Api\ScheduleApiController;
use App\Http\Controllers\StudentAttendance\Api\StudentApiController;
use App\Http\Controllers\StudentAttendance\Api\StudentPortalApiController;
use App\Http\Controllers\StudentAttendance\Api\StudentAlpApiController;
use App\Http\Controllers\StudentAttendance\Api\StudentSelfController;
use App\Http\Controllers\StudentAttendance\Api\StudentSignatureApiController;
use App\Http\Controllers\StudentAttendance\Api\StudentSosController;
use App\Http\Controllers\StudentAttendance\Api\StudentProfileChangeRequestApiController;
use App\Http\Controllers\StudentAttendance\Api\NoticeController;
use App\Http\Controllers\StorageProxyController;
use App\Http\Controllers\Api\AtlasSentinelController;
use App\Http\Controllers\Api\AtlasSentinelRemoteHelpController;
use App\Http\Controllers\Api\BiometricPunchIngestController;
use App\Http\Controllers\Api\DynaAuthController;
use App\Http\Controllers\Api\DynaController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Mobile API Routes — Student Attendance Parent App
|--------------------------------------------------------------------------
| All routes use the `api` middleware group (stateless, Sanctum token auth).
| Prefix: /api  (configured in bootstrap/app.php)
|
| Auth routes:   POST /api/mobile/login
|                DELETE /api/mobile/logout
| Student:       GET  /api/mobile/students/{barcode}
| Attendance:    GET  /api/mobile/attendance
| FCM token:     PUT  /api/mobile/fcm-token
*/

// Deep probe for the external status prober (secret header, 404 otherwise). Lives in the stateless api group on
// purpose: no session, so it keeps answering (with 'fail' values) when the database or Redis is down.
Route::get('_probe', \App\Http\Controllers\ProbeController::class)->middleware('throttle:30,1')->name('system.probe');

// Static liveness ping for the external status prober (proves the API routing stack answers; reveals nothing).
Route::get('ping', fn () => response()->json(['status' => 'ok']))->name('api.ping')->middleware('throttle:60,1');

// SNS → SES bounce/complaint events. Authenticated by SNS signature + topic ARN, not a session.
Route::post('webhooks/ses', SesWebhookController::class)->name('webhooks.ses')->middleware('throttle:60,1');

Route::prefix('mobile')->name('mobile.')->group(function () {

    // ── Public ────────────────────────────────────────────────────────────────
    // student.audit.signin only acts on the named auth routes below (reads the response for who signed in).
    Route::middleware('student.audit.signin')->group(function () {
    Route::post('/login',               [AuthController::class,  'login'])->name('login')->middleware('throttle:10,1');
    Route::post('/student/google-login',[GoogleAuthController::class, 'login'])->name('student.google-login')->middleware('throttle:10,1');
    Route::post('/student/google-link', [GoogleAuthController::class, 'link'])->name('student.google-link')->middleware('throttle:10,1');
    Route::post('/register',            [RegisterController::class, 'register'])->name('register')->middleware('throttle:5,1');
    Route::post('/student/register',    [RegisterController::class, 'registerStudent'])->name('student.register')->middleware('throttle:5,1');
    Route::post('/verify-email',        [RegisterController::class, 'verifyEmail'])->name('verify-email')->middleware('throttle:5,1');
    Route::post('/resend-verification', [RegisterController::class, 'resendVerification'])->name('resend-verification')->middleware('throttle:3,1');
    Route::post('/diagnostics/login-failure', [AuthController::class, 'reportLoginFailure'])->name('diagnostics.login-failure')->middleware('throttle:20,1');
    });

    // ── Authenticated ─────────────────────────────────────────────────────────
    Route::middleware(['auth:sanctum', 'not.suspended', 'ensure.student.active', 'student.audit'])->group(function () {

        Route::delete('/logout', [AuthController::class, 'logout'])->name('logout');

        // Update FCM device token (called on app startup / token refresh)
        Route::put('/fcm-token', [AuthController::class, 'updateFcmToken'])->name('fcm-token');

        // Notification preferences (push + email toggles)
        Route::get('/notification-preferences',  [AuthController::class, 'getNotificationPreferences'])->name('notification-preferences.show');
        Route::put('/notification-preferences',  [AuthController::class, 'updateNotificationPreferences'])->name('notification-preferences.update');

        // Announcements + Emergency Alerts (unified read-tracking, mirrors the web /notices endpoints)
        Route::get('/notices/pending', [NoticeController::class, 'pending'])->name('notices.pending');
        Route::post('/notices/{type}/{id}/acknowledge', [NoticeController::class, 'acknowledge'])
            ->whereIn('type', ['announcement', 'emergency-alert'])
            ->whereNumber('id')
            ->name('notices.acknowledge');
        Route::get('/notices/history', [NoticeController::class, 'history'])->name('notices.history');

        // Private-S3-via-proxy for mobile — reuses the exact same controller
        // method the web /media/{path} route uses (routes/web.php:279), just
        // reachable via Sanctum instead of the session guard mobile can't use.
        // Unlike the web route, this is deliberately scoped to the
        // `announcements/` prefix only — Students/Parents are a much larger,
        // less-trusted population than employees, and StorageProxyController
        // itself does no path/ownership allowlisting (any existing S3 key
        // streams if requested). The web route accepting any path is an
        // accepted existing risk for employees; extending that same breadth
        // to every mobile account would let any Student/Parent fetch
        // unrelated private files (PDS, medical records, WFH photos, etc.)
        // just by guessing a key. Posters are the only mobile use case, so
        // the prefix constraint costs nothing functionally.
        Route::get('/media/{path}', [StorageProxyController::class, 'serve'])
            ->where('path', 'announcements/.+')
            ->name('media');

        // ── Parent accounts only ──────────────────────────────────────────────
        // A parent reaches a child only through a link request the student confirms by email (LinkConfirmController).
        // There is deliberately no direct "link" or "look up by barcode" route.
        Route::middleware('parent.only')->group(function () {
            // List all students linked to this parent
            Route::get('/students', [StudentApiController::class, 'index'])->name('students.index');

            // Unlink a student from this parent contact
            Route::delete('/students/{barcode}/link', [StudentApiController::class, 'unlink'])->name('students.unlink');

            // Secure child linking via student email confirmation
            Route::get('/link-requests',        [LinkRequestController::class, 'index'])->name('link-requests.index');
            Route::post('/link-requests',       [LinkRequestController::class, 'store'])->name('link-requests.store')
                ->middleware('throttle:5,60,link-request');
            Route::delete('/link-requests/{id}',[LinkRequestController::class, 'destroy'])->name('link-requests.destroy');

            // Paginated attendance log for all linked students
            Route::get('/attendance', [AttendanceApiController::class, 'index'])->name('attendance.index');

            // Attendance summary for a specific student (today's IN/OUT)
            Route::get('/attendance/{studentId}/today', [AttendanceApiController::class, 'today'])->name('attendance.today');

            // Grades for a specific linked student (current school year)
            Route::get('/students/{studentId}/grades', [GradeApiController::class, 'show'])->name('students.grades');

            // Class schedule for a specific linked student (current school year)
            Route::get('/students/{studentId}/schedule', [ScheduleApiController::class, 'show'])->name('students.schedule');
        });

        // ── Student self-access (logged-in as student) ────────────────────────
        Route::prefix('student')->middleware('student.only')->name('student.')->group(function () {
            Route::get('/profile',    [StudentSelfController::class, 'profile'])->name('profile');
            Route::get('/photo',      [StudentSelfController::class, 'photo'])->name('photo');
            Route::get('/id-card',    [StudentSelfController::class, 'idCard'])->name('id-card');
            Route::get('/grades',     [StudentSelfController::class, 'grades'])->name('grades');
            Route::get('/schedule',   [StudentSelfController::class, 'schedule'])->name('schedule');
            Route::get('/assessments', [StudentSelfController::class, 'assessments'])->name('assessments');
            Route::get('/weekly-assessments', [StudentSelfController::class, 'weeklyAssessments'])->name('weekly-assessments');
            Route::get('/attendance', [StudentSelfController::class, 'attendance'])->name('attendance');
            Route::get('/attendance/summary', [StudentSelfController::class, 'attendanceSummary'])->name('attendance.summary');

            // E-signature setup + ALP class-list signing. Distinct limiter name (not a bare throttle:N,M: those key by user id
            // only and would share one bucket with every other unprefixed throttle in this group).
            // Page loads (status / My ALP) stay outside the limiter: one setup session makes a dozen calls.
            Route::get('/signature', [StudentSignatureApiController::class, 'status'])->name('signature.status');
            Route::get('/alp', [StudentAlpApiController::class, 'index'])->name('alp.index');
            Route::get('/alp/forms/{type}/{id}/preview', [StudentAlpApiController::class, 'previewForm'])->whereIn('type', ['document', 'report'])->whereNumber('id')->name('alp.forms.preview');
            Route::middleware('throttle:student-signature-api')->group(function () {
                Route::post('/signature', [StudentSignatureApiController::class, 'saveSignature'])->name('signature.save');
                Route::delete('/signature', [StudentSignatureApiController::class, 'removeSignature'])->name('signature.remove');
                Route::post('/signature/pin', [StudentSignatureApiController::class, 'setPin'])->name('signature.pin');
                Route::post('/signature/code', [StudentSignatureApiController::class, 'sendCode'])->name('signature.code');
                Route::post('/signature/code/verify', [StudentSignatureApiController::class, 'verifyCode'])->name('signature.code.verify');
                Route::post('/signature/unlock', [StudentSignatureApiController::class, 'unlock'])->name('signature.unlock');
                Route::post('/signature/verify-pin', [StudentSignatureApiController::class, 'verifyPin'])->name('signature.verify-pin');
                Route::post('/alp/memberships/{membership}/sign', [StudentAlpApiController::class, 'sign'])->whereNumber('membership')->name('alp.sign');
                Route::post('/alp/forms/{type}/{id}/sign', [StudentAlpApiController::class, 'signForm'])->whereNumber('id')->name('alp.forms.sign');
            });

            // Student-portal features for the AtlasGo app — mirrors the
            // /student-portal web routes via shared StudentPortal services.
            Route::prefix('portal')->name('portal.')->group(function () {
                Route::get('/dashboard', [StudentPortalApiController::class, 'dashboard'])->name('dashboard');

                Route::get('/profile', [StudentPortalApiController::class, 'profile'])->name('profile');
                Route::post('/profile/{section}', [StudentPortalApiController::class, 'saveProfileSection'])->name('profile.save')
                    ->where('section', 'academic|activities|social|career|residence|health')
                    ->middleware('throttle:30,1');

                Route::get('/medical', [StudentPortalApiController::class, 'medical'])->name('medical');
                Route::post('/medical/{section}', [StudentPortalApiController::class, 'saveMedicalSection'])->name('medical.save')
                    ->where('section', 'allergies|immunizations|medical_history|vitamins')
                    ->middleware('throttle:30,1');

                Route::get('/rh-application', [StudentPortalApiController::class, 'rhApplication'])->name('rh-application.show');
                Route::post('/rh-application', [StudentPortalApiController::class, 'storeRhApplication'])->name('rh-application.store')
                    ->middleware('throttle:6,1');

                Route::get('/leave-passes', [StudentPortalApiController::class, 'leavePasses'])->name('leave-passes.index');
                Route::post('/leave-passes', [StudentPortalApiController::class, 'storeLeavePass'])->name('leave-passes.store')
                    ->middleware('throttle:6,1');

                Route::get('/clearance', [StudentPortalApiController::class, 'clearance'])->name('clearance');
                Route::get('/clearance/pdf', [StudentPortalApiController::class, 'clearancePdf'])->name('clearance.pdf');

                Route::get('/lost-found', [StudentPortalApiController::class, 'lostFound'])->name('lost-found.index');
                Route::post('/lost-found', [StudentPortalApiController::class, 'storeLostFoundReport'])->name('lost-found.store')
                    ->middleware('throttle:6,1');
                Route::get('/lost-found/photo/{item}', [StudentPortalApiController::class, 'lostFoundPhoto'])->name('lost-found.photo')
                    ->whereNumber('item');

                Route::get('/sos/config', [StudentSosController::class, 'config'])->name('sos.config');
                Route::post('/sos/trigger', [StudentSosController::class, 'trigger'])->name('sos.trigger')
                    ->middleware('throttle:10,1');
                // Distinct prefixes here are load-bearing, not cosmetic:
                // Laravel's bare throttle:max,decay keys its bucket purely
                // by authenticated-user-id (no route component), so without
                // these two routes would share one counter with each other
                // and with every other unprefixed throttle:* route the
                // student hits — polling status would silently exhaust the
                // end route's quota.
                Route::get('/sos/{alert}', [StudentSosController::class, 'show'])->name('sos.show')
                    ->whereNumber('alert')->middleware('throttle:30,1,sos-status');
                Route::post('/sos/{alert}/end', [StudentSosController::class, 'end'])->name('sos.end')
                    ->whereNumber('alert')->middleware('throttle:10,1,sos-end');

                Route::get('/profile-update', [StudentProfileChangeRequestApiController::class, 'show'])->name('profile-update.show');
                Route::post('/profile-update', [StudentProfileChangeRequestApiController::class, 'store'])->name('profile-update.store')
                    ->middleware('throttle:6,1');

                // Class Admission Slips — needs-slip list, student requests, issued slips.
                // Distinct throttle prefix: bare throttle:N,M keys only by user id (see sos routes above).
                Route::get('/admission-slips', [AdmissionSlipApiController::class, 'index'])->name('admission-slips.index');
                Route::post('/admission-slips/requests', [AdmissionSlipApiController::class, 'store'])->name('admission-slips.requests.store')
                    ->middleware('throttle:6,1,slip-request');
                Route::delete('/admission-slips/requests/{id}', [AdmissionSlipApiController::class, 'destroy'])->name('admission-slips.requests.destroy')
                    ->whereNumber('id')->middleware('throttle:20,1,slip-cancel');
                Route::get('/admission-slips/requests/{id}/document', [AdmissionSlipApiController::class, 'requestDocument'])->name('admission-slips.requests.document')
                    ->whereNumber('id');
                Route::get('/admission-slips/{slip}/pdf', [AdmissionSlipApiController::class, 'slipPdf'])->name('admission-slips.pdf')
                    ->whereNumber('slip');
            });
        });
    });
});


// ALB health check — always returns 200
Route::get('/_ping', function () {
    return response()->json(['status' => 'ok'], 200);
})->name('api.health');

/*
|--------------------------------------------------------------------------
| Atlas Sentinel Routes
|--------------------------------------------------------------------------
| Windows desktop agent installed by MIS. Enrollment exchanges a one-time
| token (generated from the ICT Equipments page) for a long-lived device
| Sanctum token; everything after that is authenticated as that specific
| device (see EnsureAtlasSentinelDevice middleware — no cross-device access).
|
| NOTE: the 'ict-agent' URL prefix/route-name and the 'ict-agent' Sanctum
| ability string below are intentionally NOT renamed — they're the wire
| contract already baked into every enrolled device's installed agent and
| issued device token. Renaming them requires a coordinated client+server
| rollout; see the Atlas Sentinel rename plan.
*/
Route::prefix('ict-agent')->name('ict-agent.')->group(function () {
    Route::post('/enroll', [AtlasSentinelController::class, 'enroll'])
        ->name('enroll')
        ->middleware('throttle:10,1');

    Route::middleware(['auth:sanctum', 'not.suspended', 'ict-agent'])->group(function () {
        Route::get('/me', [AtlasSentinelController::class, 'me'])->name('me');
        Route::post('/checkin', [AtlasSentinelController::class, 'checkin'])->name('checkin');
        Route::post('/inventory-checkin', [AtlasSentinelController::class, 'inventoryCheckin'])->name('inventory-checkin');
        Route::get('/alerts', [AtlasSentinelController::class, 'alerts'])->name('alerts');
        Route::post('/alerts/{alert}/escalate', [AtlasSentinelController::class, 'escalate'])->name('alerts.escalate');
        Route::get('/device-summary', [AtlasSentinelController::class, 'deviceSummary'])->name('device-summary');
        Route::post('/security-incident', [AtlasSentinelController::class, 'reportSecurityIncident'])->name('security-incident');
        Route::post('/biometric-punches', [BiometricPunchIngestController::class, 'store'])->name('biometric-punches.store');
        Route::post('/report-problem', [AtlasSentinelController::class, 'reportProblem'])
            ->name('report-problem')
            ->middleware('throttle:6,1');
        Route::get('/releases/{encodedKey}', [AtlasSentinelController::class, 'releaseDownload'])->name('releases.show');

        // Remote help ("Ask for Remote Help") — attended AnyDesk sessions.
        // `current` (GET) is declared before the wildcard {helpRequest} POSTs so
        // the literal segment can never be swallowed by the binding.
        Route::get('/remote-help/current', [AtlasSentinelRemoteHelpController::class, 'current'])->name('remote-help.current');
        Route::post('/remote-help', [AtlasSentinelRemoteHelpController::class, 'request'])
            ->name('remote-help.request')
            ->middleware('throttle:6,1');
        Route::post('/remote-help/{helpRequest}/report-id', [AtlasSentinelRemoteHelpController::class, 'reportId'])->name('remote-help.report-id');
        Route::post('/remote-help/{helpRequest}/cancel', [AtlasSentinelRemoteHelpController::class, 'cancel'])->name('remote-help.cancel');
        Route::post('/remote-help/{helpRequest}/session-ended', [AtlasSentinelRemoteHelpController::class, 'sessionEnded'])->name('remote-help.session-ended');

        // Document backup — run dispatched via the checkin response; file
        // bytes go straight to Google Drive via server-issued resumable
        // sessions, never through these endpoints.
        Route::post('/backup/{run}/manifest', [AtlasSentinelController::class, 'backupManifest'])->name('backup.manifest');
        Route::post('/backup/{run}/upload-session', [AtlasSentinelController::class, 'backupUploadSession'])->name('backup.upload-session');
        Route::post('/backup/{run}/file-complete', [AtlasSentinelController::class, 'backupFileComplete'])->name('backup.file-complete');
        Route::post('/backup/{run}/complete', [AtlasSentinelController::class, 'backupComplete'])->name('backup.complete');
    });
});

/*
|--------------------------------------------------------------------------
| Dyna AI Assistant — macOS app API
|--------------------------------------------------------------------------
| Stateless, Sanctum token auth. Prefix: /api/dyna
*/

// Realtime voice gateway -> Dyna. Signed requests only (see DynaVoiceTokens); no session, no Sanctum.
Route::post('/internal/dyna/voice/ask', [\App\Http\Controllers\Internal\DynaVoiceAskController::class, 'ask'])
    ->middleware('throttle:240,1')->name('dyna.voice.ask');

Route::prefix('dyna')->name('dyna.')->group(function () {
    Route::post('/login/google', [DynaAuthController::class, 'loginWithGoogle'])->name('login.google')->middleware('throttle:10,1');
    Route::post('/login/mfa', [DynaAuthController::class, 'loginWithMfa'])->name('login.mfa')->middleware('throttle:20,1');

    Route::middleware(['auth:sanctum', 'not.suspended', 'dyna.access'])->group(function () {
        Route::post('/chat', [DynaController::class, 'chat'])->name('chat');
        Route::get('/conversations', [DynaController::class, 'conversations'])->name('conversations');
        Route::get('/conversations/{id}', [DynaController::class, 'show'])->name('conversations.show');
    });
});

/*
|--------------------------------------------------------------------------
| Software Requests — Claude Code pickup API
|--------------------------------------------------------------------------
| Static bearer token (SHA-256 stored in config). Prefix: /api/software-requests-agent
*/

Route::middleware(['swr.agent', 'throttle:60,1'])->prefix('software-requests-agent')->name('api.swr-agent.')->group(function () {
    Route::get('/queue', [\App\Http\Controllers\Api\SoftwareRequestAgentController::class, 'queue'])->name('queue');
    Route::get('/{requestNo}', [\App\Http\Controllers\Api\SoftwareRequestAgentController::class, 'show'])->name('show');
    Route::get('/{requestNo}/attachments/{attachment}', [\App\Http\Controllers\Api\SoftwareRequestAgentController::class, 'attachment'])->whereNumber('attachment')->name('attachment');
    Route::post('/{requestNo}/status', [\App\Http\Controllers\Api\SoftwareRequestAgentController::class, 'status'])->name('status');
});

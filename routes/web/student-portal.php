<?php

use Illuminate\Support\Facades\Route;

// ── Student Portal ────────────────────────────────────────────────────────────
// Public (no session required): login page + Google OAuth + logout
Route::prefix('student-portal')->name('student-portal.')->group(function () {
    Route::get('/',        [\App\Http\Controllers\StudentPortal\AuthController::class, 'showLogin'])->name('login');
    Route::get('/login',   [\App\Http\Controllers\StudentPortal\AuthController::class, 'showLogin'])->name('login.page');
    Route::get('/auth/google', [\App\Http\Controllers\StudentPortal\AuthController::class, 'redirectToGoogle'])->middleware('throttle:google-oauth')->name('auth.google');
    Route::post('/logout', [\App\Http\Controllers\StudentPortal\AuthController::class, 'logout'])->name('logout');

    // "This wasn't me" link from the signature-change notice: signed + expiring, works signed out.
    Route::get('/signature/lock/{student}', [\App\Http\Controllers\StudentPortal\SignatureController::class, 'lockViaLink'])
        ->middleware(['signed', 'throttle:student-signature-lock'])->whereNumber('student')->name('signature.lock');

    // Requires Google auth (session has google_email) but not yet linked
    Route::get('/link',  [\App\Http\Controllers\StudentPortal\AuthController::class, 'showLink'])->name('link');
    Route::post('/link', [\App\Http\Controllers\StudentPortal\AuthController::class, 'submitLink'])->name('link.submit');

    // Requires full student session (linked + authenticated)
    Route::middleware(['student.portal', 'student.audit'])->group(function () {
        Route::get('/dashboard', [\App\Http\Controllers\StudentPortal\DashboardController::class, 'index'])->name('dashboard');

        Route::get('/holiday-break', [\App\Http\Controllers\HolidayBreakController::class, 'show'])->name('holiday.show');

        Route::get('/assessments', [\App\Http\Controllers\StudentPortal\AssessmentController::class, 'index'])->name('assessments');

        Route::post('/sos/trigger', [\App\Http\Controllers\StudentPortal\SosAlertController::class, 'trigger'])->name('sos.trigger');

        Route::get('/praise-surveys', [\App\Http\Controllers\StudentPortal\PraiseSurveyController::class, 'index'])->name('praise-surveys.index');
        Route::get('/praise-surveys/{praiseSurveyRoster}', [\App\Http\Controllers\StudentPortal\PraiseSurveyController::class, 'show'])->name('praise-surveys.show');
        Route::post('/praise-surveys/{praiseSurveyRoster}', [\App\Http\Controllers\StudentPortal\PraiseSurveyController::class, 'submit'])->name('praise-surveys.submit');

        Route::get('/teacher-evaluations',                [\App\Http\Controllers\StudentPortal\TeacherEvaluationController::class, 'index'])->name('teacher-evaluations.index');
        // Everything below the index is campus-network only (see EnsureStudentOnCampus).
        Route::middleware('student.campus')->group(function () {
            Route::get('/teacher-evaluations/briefing',       [\App\Http\Controllers\StudentPortal\TeacherEvaluationController::class, 'briefing'])->name('teacher-evaluations.briefing');
            Route::post('/teacher-evaluations/briefing',      [\App\Http\Controllers\StudentPortal\TeacherEvaluationController::class, 'accept'])->name('teacher-evaluations.accept');
            Route::get('/teacher-evaluations/{task}',         [\App\Http\Controllers\StudentPortal\TeacherEvaluationController::class, 'show'])->name('teacher-evaluations.show')->whereNumber('task');
            Route::put('/teacher-evaluations/{task}/draft',   [\App\Http\Controllers\StudentPortal\TeacherEvaluationController::class, 'draft'])->name('teacher-evaluations.draft')->whereNumber('task');
            Route::post('/teacher-evaluations/{task}/submit', [\App\Http\Controllers\StudentPortal\TeacherEvaluationController::class, 'submit'])->name('teacher-evaluations.submit')->whereNumber('task');
        });

        // SEAAP (SWR-2026-0078): the ALP member's evaluation of their adviser
        Route::get('/alp-evaluation',                [\App\Http\Controllers\StudentPortal\SeaapController::class, 'index'])->name('alp-evaluation.index');
        Route::post('/alp-evaluation/consent',       [\App\Http\Controllers\StudentPortal\SeaapController::class, 'accept'])->name('alp-evaluation.accept');
        Route::put('/alp-evaluation/{task}/draft',   [\App\Http\Controllers\StudentPortal\SeaapController::class, 'draft'])->name('alp-evaluation.draft')->whereNumber('task');
        Route::post('/alp-evaluation/{task}/submit', [\App\Http\Controllers\StudentPortal\SeaapController::class, 'submit'])->name('alp-evaluation.submit')->whereNumber('task');

        Route::get('/profile',                   [\App\Http\Controllers\StudentPortal\ProfileController::class, 'show'])->name('profile');

        // Digital Signature — signature image, signing PIN, emailed-code proof, lock (see SignatureController)
        Route::get('/signature', [\App\Http\Controllers\StudentPortal\SignatureController::class, 'show'])->name('signature');
        Route::middleware('throttle:student-signature')->group(function () {
            Route::post('/signature', [\App\Http\Controllers\StudentPortal\SignatureController::class, 'saveSignature'])->name('signature.save');
            Route::delete('/signature', [\App\Http\Controllers\StudentPortal\SignatureController::class, 'removeSignature'])->name('signature.remove');
            Route::post('/signature/pin', [\App\Http\Controllers\StudentPortal\SignatureController::class, 'setPin'])->name('signature.pin');
            Route::post('/signature/code', [\App\Http\Controllers\StudentPortal\SignatureController::class, 'sendCode'])->name('signature.code');
            Route::post('/signature/code/verify', [\App\Http\Controllers\StudentPortal\SignatureController::class, 'verifyCode'])->name('signature.code.verify');
            Route::post('/signature/unlock', [\App\Http\Controllers\StudentPortal\SignatureController::class, 'unlock'])->name('signature.unlock');
            Route::post('/signature/verify-pin', [\App\Http\Controllers\StudentPortal\SignatureController::class, 'verifyPin'])->name('signature.verify-pin');
        });

        // My ALP — the student's ALP membership and signing their row of the Official Class List (DSA-29)
        Route::get('/alp', [\App\Http\Controllers\StudentPortal\AlpController::class, 'index'])->name('alp');
        Route::get('/alp/notices/{notice}/files/{file}', [\App\Http\Controllers\StudentPortal\AlpController::class, 'noticeFile'])->whereNumber(['notice', 'file'])->name('alp.notices.file');
        Route::get('/alp/certificates/{certificate}', [\App\Http\Controllers\StudentPortal\AlpController::class, 'certificate'])->whereNumber('certificate')->name('alp.certificate');
        Route::post('/alp/notices/{notice}/read', [\App\Http\Controllers\StudentPortal\AlpController::class, 'noticeRead'])->whereNumber('notice')->name('alp.notices.read');
        Route::post('/alp/notices/read-all', [\App\Http\Controllers\StudentPortal\AlpController::class, 'noticesReadAll'])->name('alp.notices.read-all');
        Route::post('/alp/memberships/{membership}/sign', [\App\Http\Controllers\StudentPortal\AlpController::class, 'sign'])
            ->middleware('throttle:student-signature')->whereNumber('membership')->name('alp.sign');
        // ALP President/Treasurer signing the QMS forms where their name has a slot
        Route::get('/alp/forms/{type}/{id}/preview', [\App\Http\Controllers\StudentPortal\AlpController::class, 'previewForm'])
            ->whereIn('type', ['document', 'report'])->whereNumber('id')->name('alp.forms.preview');
        Route::post('/alp/forms/{type}/{id}/sign', [\App\Http\Controllers\StudentPortal\AlpController::class, 'signForm'])
            ->middleware('throttle:student-signature')->whereNumber('id')->name('alp.forms.sign');

        Route::post('/profile/{section}',        [\App\Http\Controllers\StudentPortal\ProfileController::class, 'saveSection'])->name('profile.save')
            ->where('section', 'academic|activities|social|career|residence|health');

        Route::get('/medical',                   [\App\Http\Controllers\StudentPortal\MedicalController::class, 'show'])->name('medical');
        Route::post('/medical/{section}',        [\App\Http\Controllers\StudentPortal\MedicalController::class, 'saveSection'])->name('medical.save')
            ->where('section', 'allergies|immunizations|medical_history|vitamins');

        Route::get('/rh-application',  [\App\Http\Controllers\StudentPortal\RhApplicationController::class, 'show'])->name('rh-application.show');
        Route::post('/rh-application', [\App\Http\Controllers\StudentPortal\RhApplicationController::class, 'store'])->name('rh-application.store');

        Route::get('/leave-passes',  [\App\Http\Controllers\StudentPortal\RhLeavePassController::class, 'index'])->name('rh-leave-passes.index');
        Route::post('/leave-passes', [\App\Http\Controllers\StudentPortal\RhLeavePassController::class, 'store'])->name('rh-leave-passes.store');

        Route::get('/admission-slips',                         [\App\Http\Controllers\StudentPortal\AdmissionSlipController::class, 'index'])->name('admission-slips.index');
        Route::post('/admission-slips/requests',               [\App\Http\Controllers\StudentPortal\AdmissionSlipController::class, 'store'])->name('admission-slips.store');
        Route::delete('/admission-slips/requests/{id}',        [\App\Http\Controllers\StudentPortal\AdmissionSlipController::class, 'destroy'])->name('admission-slips.destroy')->whereNumber('id');
        Route::get('/admission-slips/requests/{id}/document', [\App\Http\Controllers\StudentPortal\AdmissionSlipController::class, 'requestDocument'])->name('admission-slips.document')->whereNumber('id');
        Route::get('/admission-slips/{slip}/pdf',              [\App\Http\Controllers\StudentPortal\AdmissionSlipController::class, 'slipPdf'])->name('admission-slips.pdf')->whereNumber('slip');

        Route::get('/lost-found',               [\App\Http\Controllers\StudentPortal\LostFoundController::class, 'show'])->name('lost-found');
        Route::post('/lost-found',              [\App\Http\Controllers\StudentPortal\LostFoundController::class, 'store'])->name('lost-found.store');
        Route::get('/lost-found/photo/{item}',  [\App\Http\Controllers\StudentPortal\LostFoundController::class, 'photo'])->name('lost-found.photo')->whereNumber('item');

        // Must be registered before the {course} wildcard.
        Route::get('/learn/file/{fileId}', [\App\Http\Controllers\StudentPortal\LearnController::class, 'file'])
            ->name('learn.file')->where('fileId', '[a-zA-Z0-9_.=-]+');
        Route::get('/learn/{course}/cover', [\App\Http\Controllers\StudentPortal\LearnController::class, 'cover'])->name('learn.cover');
        Route::get('/learn', [\App\Http\Controllers\StudentPortal\LearnController::class, 'index'])->name('learn.index');
        Route::get('/learn/{course}', [\App\Http\Controllers\StudentPortal\LearnController::class, 'show'])->name('learn.show');
        Route::post('/learn/assignments/{assignment}/submit', [\App\Http\Controllers\StudentPortal\LearnController::class, 'submit'])->name('learn.assignments.submit');
        Route::get('/learn/submissions/{submission}/file', [\App\Http\Controllers\StudentPortal\LearnController::class, 'submissionFile'])->name('learn.submissions.file');

        Route::post('/learn/quizzes/{quiz}/attempts', [\App\Http\Controllers\StudentPortal\QuizAttemptController::class, 'start'])->name('learn.quiz-attempts.start');
        Route::put('/learn/quiz-attempts/{attempt}/answers/{question}', [\App\Http\Controllers\StudentPortal\QuizAttemptController::class, 'answer'])->name('learn.quiz-attempts.answer');
        Route::post('/learn/quiz-attempts/{attempt}/submit', [\App\Http\Controllers\StudentPortal\QuizAttemptController::class, 'submit'])->name('learn.quiz-attempts.submit');
        Route::get('/learn/quiz-attempts/{attempt}', [\App\Http\Controllers\StudentPortal\QuizAttemptController::class, 'show'])->name('learn.quiz-attempts.show');
        Route::get('/learn/discussions/{discussion}', [\App\Http\Controllers\StudentPortal\DiscussionController::class, 'show'])->name('learn.discussions.show');
        Route::post('/learn/discussions/{discussion}/posts', [\App\Http\Controllers\StudentPortal\DiscussionPostController::class, 'store'])->name('learn.discussion-posts.store');
        Route::put('/learn/discussion-posts/{post}', [\App\Http\Controllers\StudentPortal\DiscussionPostController::class, 'update'])->name('learn.discussion-posts.update');
        Route::delete('/learn/discussion-posts/{post}', [\App\Http\Controllers\StudentPortal\DiscussionPostController::class, 'destroy'])->name('learn.discussion-posts.destroy');
    });
});

// ── Teacher Class Attendance (NFC Tap-In) ────────────────────────────────────
Route::middleware(['auth'])->group(function () {
    // NFC tap endpoint — NFC tag encodes /class-tap/{uuid}, auto-logs on load.
    // nfc_uuid is never printed/exposed via the QR — this route is only ever
    // reachable by physically tapping the tag.
    Route::get('/class-tap/{uuid}', [\App\Http\Controllers\TeacherAttendanceController::class, 'tap'])
        ->name('class-tap')
        ->where('uuid', '[0-9a-f\-]{36}');

    // QR tap endpoint — printed card encodes /class-tap-qr/{qr_token}, a
    // separate secret from nfc_uuid. Always renders the confirm page, which
    // gates on location/network before any attendance is recorded.
    Route::get('/class-tap-qr/{qrToken}', [\App\Http\Controllers\TeacherAttendanceController::class, 'tapViaQr'])
        ->name('class-tap-qr')
        ->where('qrToken', '[A-Za-z0-9]{40}');

    Route::post('/class-tap-qr/{qrToken}/confirm', [\App\Http\Controllers\TeacherAttendanceController::class, 'confirmQrTap'])
        ->name('class-tap-qr.confirm')
        ->where('qrToken', '[A-Za-z0-9]{40}');

    // Monitoring dashboard (AUH / CID Chief / Admin)
    Route::get('/teacher-attendance',        [\App\Http\Controllers\TeacherAttendanceController::class, 'index'])->name('teacher-attendance.index');
    Route::get('/teacher-attendance/export', [\App\Http\Controllers\TeacherAttendanceController::class, 'export'])->name('teacher-attendance.export');
});

/*
|--------------------------------------------------------------------------
| Work Substitution Plans (PSHS-00-F-HRU-34)
|--------------------------------------------------------------------------
| Filing needs wsp.file; every other action is gated by the plan itself (teacher, unit head,
| covering substitute, wsp.view_all) inside the service, so substitutes and approvers need no role.
*/
Route::middleware(['auth'])->prefix('work-substitution-plans')->name('work-substitution-plans.')->group(function () {
    $c = \App\Http\Controllers\WorkSubstitution\WorkSubstitutionPlanController::class;

    Route::get('/', [$c, 'index'])->name('index');
    Route::get('/create', [$c, 'create'])->name('create');
    Route::get('/candidates', [$c, 'candidates'])->name('candidates');
    Route::post('/', [$c, 'store'])->name('store');
    Route::patch('/periods/{period}/accomplished', [$c, 'accomplished'])->name('accomplished');
    Route::get('/{plan}', [$c, 'show'])->name('show');
    Route::get('/{plan}/edit', [$c, 'edit'])->name('edit');
    Route::put('/{plan}', [$c, 'update'])->name('update');
    Route::get('/{plan}/pdf', [$c, 'pdf'])->name('pdf');
    Route::post('/{plan}/submit', [$c, 'submit'])->name('submit');
    Route::post('/{plan}/approve', [$c, 'approve'])->name('approve');
    Route::post('/{plan}/return', [$c, 'returnPlan'])->name('return');
    Route::post('/{plan}/cancel', [$c, 'cancel'])->name('cancel');
});

/*
|--------------------------------------------------------------------------
| Authentication Routes
|--------------------------------------------------------------------------
*/

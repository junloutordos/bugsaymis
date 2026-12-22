<?php

use App\Http\Controllers\ProfileController;
use App\Http\Controllers\PerformanceIndicatorController;
use App\Http\Controllers\WorkDistributionPlanController;
use App\Http\Controllers\EmployeeIPCRController;
use App\Http\Controllers\DivisionChiefIPCRController;
use App\Http\Controllers\HRIPCRController;
use App\Http\Controllers\PMTIPCRController;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

    // Collection Categories (CRUD for librarians/admins)
    Route::get('/library/collection-categories', [\App\Http\Controllers\LibraryCollectionCategoriesController::class, 'index'])
        ->name('library.collection-categories.index')
        ->middleware('permission:library.manage');
    Route::post('/library/collection-categories', [\App\Http\Controllers\LibraryCollectionCategoriesController::class, 'store'])
        ->name('library.collection-categories.store')
        ->middleware('permission:library.manage');
    Route::put('/library/collection-categories/{id}', [\App\Http\Controllers\LibraryCollectionCategoriesController::class, 'update'])
        ->name('library.collection-categories.update')
        ->middleware('permission:library.manage');
    Route::delete('/library/collection-categories/{id}', [\App\Http\Controllers\LibraryCollectionCategoriesController::class, 'destroy'])
        ->name('library.collection-categories.destroy')
        ->middleware('permission:library.manage');
    Route::middleware('permission:ipcr.view')->group(function () {

        // ── Performance Indicators ──────────────────────────────────────────
        Route::get('/performance-indicators', [PerformanceIndicatorController::class, 'index'])->name('performanceindicator.index');
        Route::post('performance-indicators', [PerformanceIndicatorController::class, 'store'])->name('performanceindicator.store');
        Route::put('performance-indicators/{performanceIndicator}', [PerformanceIndicatorController::class, 'update'])->name('performanceindicator.update');
        Route::delete('performance-indicators/{performanceIndicator}', [PerformanceIndicatorController::class, 'destroy'])->name('performanceindicator.destroy');

        // ── Work Distribution Plans ─────────────────────────────────────────
        Route::get('/work-distributions', [WorkDistributionPlanController::class, 'index'])->name('workdistribution.index');
        Route::post('work-distributions', [WorkDistributionPlanController::class, 'store'])->name('workdistribution.store');
        Route::put('work-distributions/{id}', [WorkDistributionPlanController::class, 'update'])->name('workdistribution.update');
        Route::delete('work-distributions/{id}', [WorkDistributionPlanController::class, 'destroy'])->name('workdistribution.destroy');

        // ── Employee IPCR ───────────────────────────────────────────────────
        Route::get('/employee-ipcr', [EmployeeIPCRController::class, 'index'])->name('employee-ipcr.index');
        Route::post('/employee-ipcr', [EmployeeIPCRController::class, 'store'])->name('employee-ipcr.store')->middleware('permission:ipcr.create');
        Route::put('/employee-ipcr/{employeeIPCR}', [EmployeeIPCRController::class, 'update'])->name('employee-ipcr.update')->middleware('permission:ipcr.update');
        Route::delete('/employee-ipcr/{employeeIPCR}', [EmployeeIPCRController::class, 'destroy'])->name('employee-ipcr.destroy')->middleware('permission:ipcr.update');
        Route::post('/employee-ipcr/{employeeIPCR}/plans', [EmployeeIPCRController::class, 'addPlans'])->name('employee-ipcr.addPlans')->middleware('permission:ipcr.update');
        Route::get('/employee-ipcr/{id}', [EmployeeIPCRController::class, 'show'])->name('employee-ipcr.show');
        Route::get('/employee-ipcr/{id}/pdf', [\App\Http\Controllers\IPCRV1PdfController::class, 'show'])->name('employee-ipcr.pdf');
        Route::put('employee-ipcr-plan/{ipcr}/{plan}', [EmployeeIPCRController::class, 'updateSelfRating'])->name('employee-ipcr-plan.updateSelfRating')->middleware('permission:ipcr.update');
        Route::post('/employee-ipcr/{employeeIPCR}/submit-review', [EmployeeIPCRController::class, 'submitForReview'])->name('employee-ipcr.submitReview')->middleware('permission:ipcr.submit');
        Route::post('/employee-ipcr/{employeeIPCR}/submit-rating', [EmployeeIPCRController::class, 'submitForRating'])->name('employee-ipcr.submitRating')->middleware('permission:ipcr.submit');
        Route::delete('/employee-ipcr/{employeeIPCR}/plans/{plan}', [EmployeeIPCRController::class, 'removePlan'])->name('employee-ipcr.removePlan')->middleware('permission:ipcr.update');
        Route::post('/employee-ipcr/{employeeIPCR}/resubmit', [EmployeeIPCRController::class, 'resubmit'])->name('employee-ipcr.resubmit')->middleware('permission:ipcr.submit');
        Route::post('/employee-ipcr/{employeeIPCR}/pull-fl-accomplishments', [EmployeeIPCRController::class, 'pullFLAccomplishments'])->name('employee-ipcr.pullFL')->middleware('permission:ipcr.update');
        Route::post('/employee-ipcr/{employeeIPCR}/generate-faculty-targets', [EmployeeIPCRController::class, 'generateFacultyTargets'])->name('employee-ipcr.generateFacultyTargets')->middleware('permission:ipcr.update');
        Route::put('/employee-ipcr/{employeeIPCR}/plans/{plan}/individual-target', [EmployeeIPCRController::class, 'updateIndividualTarget'])->name('employee-ipcr.updateIndividualTarget')->middleware('permission:ipcr.update');

        // ── Division Chief IPCR ─────────────────────────────────────────────
        Route::get('/division-chief/ipcrs', [DivisionChiefIPCRController::class, 'index'])->name('division-chief-ipcr.index');
        Route::get('/division-chief-employee-ipcr/{id}', [DivisionChiefIPCRController::class, 'show'])->name('division-employee-ipcr.show');
        // savePlanRemark stays at ipcr.view — non-DC raters (unit heads / committee heads) use it; controller enforces the actor
        Route::put('/division-chief-employee-ipcr-plan/{ipcr}/{plan}/remark', [DivisionChiefIPCRController::class, 'savePlanRemark'])->name('division-chief-employee-ipcr-plan.remark');
        // Supervisor-stage actions stay at ipcr.view — Academic Unit Heads and
        // the ACIDAA (Faculty role, no ipcr.approve) act here for CID faculty;
        // IPCRWorkflowService::assertCanManage enforces the actual actor
        // (same precedent as rateIPCRPlan / savePlanRemark above).
        Route::post('/division-chief-employee-ipcr/{employeeIPCR}/targetsapproval', [DivisionChiefIPCRController::class, 'approveTargets'])->name('division-chief-employee-ipcr.targetsapproval');
        Route::post('/division-chief-employee-ipcr/{employeeIPCR}/disapprove', [DivisionChiefIPCRController::class, 'disapproveTargets'])->name('division-chief-employee-ipcr.disapprove');
        Route::post('/division-chief-employee-ipcr/{employeeIPCR}/return-accomplishment', [DivisionChiefIPCRController::class, 'returnAccomplishment'])->name('division-chief-employee-ipcr.returnAccomplishment');
        Route::post('/division-chief-employee-ipcr/{employeeIPCR}/saveratings', [DivisionChiefIPCRController::class, 'saveRatings'])->name('division-chief-employee-ipcr.saveratings');
        Route::post('/division-chief-employee-ipcr/{employeeIPCR}/save-comments', [DivisionChiefIPCRController::class, 'saveComments'])->name('division-chief-employee-ipcr.savecomments');

        // Coaching & Mentoring Journal — gated by IPCRWorkflowService::assertCanManage (immediate supervisor / OCD)
        Route::post('/division-chief-employee-ipcr/{employeeIPCR}/coaching-sessions', [\App\Http\Controllers\IPCRCoachingSessionController::class, 'store'])->name('ipcr-coaching-sessions.store');
        Route::delete('/division-chief-employee-ipcr/{employeeIPCR}/coaching-sessions/{coachingSession}', [\App\Http\Controllers\IPCRCoachingSessionController::class, 'destroy'])->name('ipcr-coaching-sessions.destroy');

        // Ministerial / endorsement actions — Division Chiefs only
        Route::middleware('permission:ipcr.approve')->group(function () {
            Route::post('/division-chief-employee-ipcr/{employeeIPCR}/submit-to-pmt', [DivisionChiefIPCRController::class, 'submitToPMT'])->name('division-chief-employee-ipcr.submitToPMT');
            Route::post('/division-chief-employee-ipcr/{employeeIPCR}/return-from-pmt', [DivisionChiefIPCRController::class, 'returnFromPMT'])->name('division-chief-employee-ipcr.returnFromPMT');
            Route::post('/division-chief-employee-ipcr/submit-to-hr', [DivisionChiefIPCRController::class, 'submitToHR'])->name('division-chief-ipcr.submitToHR');
        });

        // ── Rating Periods / Fiscal Years (requires ipcr.admin) ────────────
        Route::middleware('permission:ipcr.admin')->group(function () {
            Route::get('/performance-management/rating-periods', [\App\Http\Controllers\IPCRRatingPeriodController::class, 'index'])->name('ipcr-rating-periods.index');
            Route::post('/performance-management/rating-periods/fiscal-year', [\App\Http\Controllers\IPCRRatingPeriodController::class, 'storeFiscalYear'])->name('ipcr-rating-periods.storeFiscalYear');
            Route::put('/performance-management/rating-periods/{period}', [\App\Http\Controllers\IPCRRatingPeriodController::class, 'update'])->name('ipcr-rating-periods.update');
            Route::post('/performance-management/rating-periods/{period}/close', [\App\Http\Controllers\IPCRRatingPeriodController::class, 'close'])->name('ipcr-rating-periods.close');
            Route::post('/performance-management/rating-periods/{period}/reopen', [\App\Http\Controllers\IPCRRatingPeriodController::class, 'reopen'])->name('ipcr-rating-periods.reopen');
            Route::put('/performance-management/rating-periods/{period}/progress-cadence', [\App\Http\Controllers\IPCRV2\ProgressReportController::class, 'setCadence'])->name('ipcr-rating-periods.setCadence');
            Route::post('/performance-management/rating-periods/{period}/set-current', [\App\Http\Controllers\IPCRRatingPeriodController::class, 'setCurrent'])->name('ipcr-rating-periods.setCurrent');
            Route::post('/performance-management/rating-periods/copy-framework', [\App\Http\Controllers\IPCRRatingPeriodController::class, 'copyFramework'])->name('ipcr-rating-periods.copyFramework');
        });

        // ── PMT Review (requires ipcr.approve) ─────────────────────────────
        Route::middleware('permission:ipcr.approve')->group(function () {
            Route::get('/pmt/ipcrs', [PMTIPCRController::class, 'index'])->name('pmt-ipcr.index');
            Route::get('/pmt/ipcrs/{id}', [PMTIPCRController::class, 'show'])->name('pmt-ipcr.show');
            Route::post('/pmt/ipcrs/{employeeIPCR}/approve', [PMTIPCRController::class, 'approve'])->name('pmt-ipcr.approve');
            Route::post('/pmt/ipcrs/{employeeIPCR}/return', [PMTIPCRController::class, 'returnForRevision'])->name('pmt-ipcr.return');
            Route::post('/pmt/ipcrs/{employeeIPCR}/director-sign', [PMTIPCRController::class, 'directorSign'])->name('pmt-ipcr.directorSign');
        });

        // ── HR IPCR Review (requires ipcr.monitor) ─────────────────────────
        Route::middleware('permission:ipcr.monitor')->group(function () {
            Route::get('/hr/ipcrs', [HRIPCRController::class, 'index'])->name('hr-ipcr.index');
            Route::get('/hr/ipcrs/{id}', [HRIPCRController::class, 'show'])->name('hr-ipcr.show');
            Route::post('/hr/ipcrs/{employeeIPCR}/submit-to-pmt', [HRIPCRController::class, 'submitToPMT'])->name('hr-ipcr.submitToPMT');
            Route::post('/hr/ipcrs/batch-submit-to-pmt', [HRIPCRController::class, 'batchSubmitToPMT'])->name('hr-ipcr.batchSubmitToPMT');
        });
    });

    // ── Admin IPCR Monitoring — read-only view across every stage ──────────
    Route::middleware('role:Administrator')->group(function () {
        Route::get('/admin/ipcrs', [\App\Http\Controllers\AdminIPCRController::class, 'index'])->name('admin-ipcr.index');
        Route::get('/admin/ipcrs/{id}', [\App\Http\Controllers\AdminIPCRController::class, 'show'])->name('admin-ipcr.show');
    });

    Route::middleware('role:Faculty')->group(function () {
        Route::get('/faculty/reports', fn () => Inertia::render('Faculty/Reports'))->name('faculty.reports');
    });

    Route::middleware('role:Staff')->group(function () {
        Route::get('/staff/tasks', fn () => Inertia::render('Staff/Tasks'))->name('staff.tasks');
    });

    Route::middleware('role:Student')->group(function () {
        Route::get('/student/courses', fn () => Inertia::render('Student/Courses'))->name('student.courses');
    });

    Route::middleware('role:Parent')->group(function () {
        Route::get('/parent/overview', fn () => Inertia::render('Parent/Overview'))->name('parent.overview');
    });

    /*
    |--------------------------------------------------------------------------
    | Profile
    |--------------------------------------------------------------------------
    */
    // Doctor schedules removed — routes deleted

    Route::get('/profile',   [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::put('/profile/appearance', [\App\Http\Controllers\AppearanceController::class, 'update'])->name('profile.appearance.update');
    Route::get('/profile/notifications',  [\App\Http\Controllers\NotificationSettingsController::class, 'show'])->name('profile.notifications');
    Route::put('/profile/notifications',  [\App\Http\Controllers\NotificationSettingsController::class, 'update'])->name('profile.notifications.update');
    Route::post('/profile/notifications/pause', [\App\Http\Controllers\NotificationSettingsController::class, 'pause'])->name('profile.notifications.pause');
    Route::get('/profile/notifications/digests', [\App\Http\Controllers\DigestPreferenceController::class, 'show'])->name('profile.digests');
    Route::put('/profile/notifications/digests', [\App\Http\Controllers\DigestPreferenceController::class, 'update'])->name('profile.digests.update');
    Route::get('/profile/notifications/digests/{key}/preview', [\App\Http\Controllers\DigestPreferenceController::class, 'preview'])->middleware('throttle:20,1')->name('profile.digests.preview');
    Route::post('/preferences/student-sort', [\App\Http\Controllers\StudentListSortController::class, 'update'])->name('preferences.student-sort');

    // Employee Digital ID — own card, print layout with verify QR
    Route::get('/profile/id-card', [\App\Http\Controllers\EmployeeIdController::class, 'show'])->name('profile.id-card');

    // Employee Digital ID — self-service front-first flip-card view (screen only)
    Route::get('/profile/digital-id', [\App\Http\Controllers\EmployeeIdController::class, 'digitalId'])->name('profile.digital-id');

    // Mandatory hire year/month prompt — generates employee_idno_new
    Route::post('/profile/employee-id/setup', [\App\Http\Controllers\HR\EmployeeIdSetupController::class, 'store'])->name('employee-id.setup');

    // Second mandatory prompt — date of birth, residential address, emergency contact
    Route::post('/profile/essential-info/setup', [\App\Http\Controllers\HR\EmployeeEssentialInfoController::class, 'store'])->name('essential-info.setup');

    // Digital Signature — profile setup
    Route::get('/profile/signature/activity', [\App\Http\Controllers\SignatureActivityController::class, 'index'])->name('signature.activity');
    Route::get('/profile/signature/activity/export', [\App\Http\Controllers\SignatureActivityController::class, 'export'])->name('signature.activity.export');
    Route::get('/profile/signature/activity/pdf', [\App\Http\Controllers\SignatureActivityController::class, 'pdf'])->middleware('throttle:20,1')->name('signature.activity.pdf');
    Route::get('/profile/signature/activity/xlsx', [\App\Http\Controllers\SignatureActivityController::class, 'xlsx'])->middleware('throttle:20,1')->name('signature.activity.xlsx');
    Route::post('/profile/signature/activity/lock', [\App\Http\Controllers\SignatureActivityController::class, 'lock'])->middleware('throttle:6,1')->name('signature.activity.lock');
    Route::get('/signature-activity/{user}', [\App\Http\Controllers\SignatureActivityController::class, 'user'])->name('signature.activity.user');
    Route::get('/signature-activity/{user}/export', [\App\Http\Controllers\SignatureActivityController::class, 'exportUser'])->name('signature.activity.user.export');
    Route::get('/signature-activity/{user}/pdf', [\App\Http\Controllers\SignatureActivityController::class, 'pdfUser'])->middleware('throttle:20,1')->name('signature.activity.user.pdf');
    Route::get('/signature-activity/{user}/xlsx', [\App\Http\Controllers\SignatureActivityController::class, 'xlsxUser'])->middleware('throttle:20,1')->name('signature.activity.user.xlsx');
    Route::get('/profile/signature', [\App\Http\Controllers\UserSignatureController::class, 'show'])->name('profile.signature');
    Route::post('/profile/signature', [\App\Http\Controllers\UserSignatureController::class, 'saveSignature'])->middleware('throttle:6,1')->name('profile.signature.save');
    Route::delete('/profile/signature', [\App\Http\Controllers\UserSignatureController::class, 'removeSignature'])->middleware('throttle:6,1')->name('profile.signature.remove');
    Route::post('/profile/signature/pin', [\App\Http\Controllers\UserSignatureController::class, 'setPin'])->middleware('throttle:6,1')->name('profile.signature.pin');
    Route::post('/profile/signature/code', [\App\Http\Controllers\UserSignatureController::class, 'sendCode'])->middleware('throttle:6,1')->name('profile.signature.code');
    Route::post('/profile/signature/code/verify', [\App\Http\Controllers\UserSignatureController::class, 'verifyCode'])->middleware('throttle:10,1')->name('profile.signature.code.verify');
    Route::post('/profile/signature/unlock', [\App\Http\Controllers\UserSignatureController::class, 'unlock'])->middleware('throttle:6,1')->name('profile.signature.unlock');
    Route::post('/admin/users/{user}/signature/reset', [\App\Http\Controllers\UserSignatureController::class, 'adminReset'])->middleware(['throttle:10,1', 'mfa.fresh'])->whereNumber('user')->name('admin.signature.reset');
    Route::post('/profile/signature/verify-pin', [\App\Http\Controllers\UserSignatureController::class, 'verifyPin'])->name('profile.signature.verify-pin');
    Route::middleware('passkeys.enabled')->group(function () {
        Route::post('/profile/signature/passkey/options', [\App\Http\Controllers\UserSignatureController::class, 'passkeyOptions'])->middleware('throttle:30,1')->name('profile.signature.passkey.options');
        Route::post('/profile/signature/passkey/verify', [\App\Http\Controllers\UserSignatureController::class, 'passkeyVerify'])->middleware('throttle:30,1')->name('profile.signature.passkey.verify');
        Route::post('/profile/signature/passkey/enable', [\App\Http\Controllers\UserSignatureController::class, 'passkeyEnable'])->middleware('throttle:10,1')->name('profile.signature.passkey.enable');
        Route::post('/profile/signature/passkey/disable', [\App\Http\Controllers\UserSignatureController::class, 'passkeyDisable'])->middleware('throttle:10,1')->name('profile.signature.passkey.disable');
    });

    /*
    |--------------------------------------------------------------------------
    | Recruitment & Selection Module
    |--------------------------------------------------------------------------
    */
    Route::prefix('recruitment')->name('recruitment.')->group(function () {

        // ── Recruitment Types (admin config) ─────────────────────────────────
        Route::get('/types', [\App\Http\Controllers\Recruitment\RecruitmentTypeController::class, 'index'])
            ->name('types.index');
        Route::put('/types/{recruitmentType}', [\App\Http\Controllers\Recruitment\RecruitmentTypeController::class, 'update'])
            ->name('types.update');
        // Evaluation criteria sub-resource
        Route::post('/types/{recruitmentType}/criteria', [\App\Http\Controllers\Recruitment\RecruitmentTypeController::class, 'storeCriteria'])
            ->name('types.criteria.store');
        Route::put('/types/{recruitmentType}/criteria/{criterion}', [\App\Http\Controllers\Recruitment\RecruitmentTypeController::class, 'updateCriteria'])
            ->name('types.criteria.update');
        Route::delete('/types/{recruitmentType}/criteria/{criterion}', [\App\Http\Controllers\Recruitment\RecruitmentTypeController::class, 'destroyCriteria'])
            ->name('types.criteria.destroy');
        // Onboarding requirements sub-resource
        Route::post('/types/{recruitmentType}/onboarding', [\App\Http\Controllers\Recruitment\RecruitmentTypeController::class, 'storeOnboarding'])
            ->name('types.onboarding.store');
        Route::delete('/types/{recruitmentType}/onboarding/{requirement}', [\App\Http\Controllers\Recruitment\RecruitmentTypeController::class, 'destroyOnboarding'])
            ->name('types.onboarding.destroy');

        // ── Job Items ─────────────────────────────────────────────────────────
        Route::get('/job-items', [\App\Http\Controllers\Recruitment\JobItemController::class, 'index'])
            ->name('job-items.index');
        Route::post('/job-items', [\App\Http\Controllers\Recruitment\JobItemController::class, 'store'])
            ->middleware('permission:recruitment.manage')
            ->name('job-items.store');
        Route::put('/job-items/{jobItem}', [\App\Http\Controllers\Recruitment\JobItemController::class, 'update'])
            ->middleware('permission:recruitment.manage')
            ->name('job-items.update');
        Route::patch('/job-items/{jobItem}/status', [\App\Http\Controllers\Recruitment\JobItemController::class, 'changeStatus'])
            ->middleware('permission:recruitment.manage')
            ->name('job-items.status');
        Route::post('/job-items/{jobItem}/publish', [\App\Http\Controllers\Recruitment\JobItemController::class, 'publish'])
            ->middleware('permission:recruitment.publish')
            ->name('job-items.publish');
        Route::delete('/job-items/{jobItem}', [\App\Http\Controllers\Recruitment\JobItemController::class, 'destroy'])
            ->middleware('permission:recruitment.manage')
            ->name('job-items.destroy');
        Route::get('/job-items/{jobItem}/art-card/{type}', [\App\Http\Controllers\Recruitment\JobItemController::class, 'downloadArtCard'])
            ->name('job-items.art-card.download');
        Route::post('/job-items/{jobItem}/art-card/regenerate', [\App\Http\Controllers\Recruitment\JobItemController::class, 'regenerateArtCard'])
            ->middleware('permission:recruitment.manage')
            ->name('job-items.art-card.regenerate');

        // ── Applicants ────────────────────────────────────────────────────────
        Route::get('/applicants', [\App\Http\Controllers\Recruitment\ApplicantController::class, 'index'])
            ->name('applicants.index');
        Route::get('/applicants/{applicant}', [\App\Http\Controllers\Recruitment\ApplicantController::class, 'show'])
            ->name('applicants.show');
        Route::post('/applicants', [\App\Http\Controllers\Recruitment\ApplicantController::class, 'store'])
            ->name('applicants.store');
        Route::put('/applicants/{applicant}', [\App\Http\Controllers\Recruitment\ApplicantController::class, 'update'])
            ->name('applicants.update');
        Route::delete('/applicants/{applicant}', [\App\Http\Controllers\Recruitment\ApplicantController::class, 'destroy'])
            ->name('applicants.destroy');
        // Documents
        Route::get('/applicants/{applicant}/documents/{document}/file', [\App\Http\Controllers\Recruitment\ApplicantController::class, 'documentFile'])
            ->middleware('permission:recruitment.view|recruitment.manage')
            ->name('applicants.documents.file');
        Route::post('/applicants/{applicant}/documents', [\App\Http\Controllers\Recruitment\ApplicantController::class, 'uploadDocument'])
            ->name('applicants.documents.upload');
        Route::patch('/applicants/{applicant}/documents/{document}/verify', [\App\Http\Controllers\Recruitment\ApplicantController::class, 'verifyDocument'])
            ->name('applicants.documents.verify');
        Route::delete('/applicants/{applicant}/documents/{document}', [\App\Http\Controllers\Recruitment\ApplicantController::class, 'destroyDocument'])
            ->name('applicants.documents.destroy');

        // ── Applications ──────────────────────────────────────────────────────
        Route::get('/applications', [\App\Http\Controllers\Recruitment\ApplicationController::class, 'index'])
            ->name('applications.index');
        Route::get('/applications/{application}', [\App\Http\Controllers\Recruitment\ApplicationController::class, 'show'])
            ->name('applications.show');
        Route::post('/applications', [\App\Http\Controllers\Recruitment\ApplicationController::class, 'store'])
            ->name('applications.store');
        Route::patch('/applications/{application}/advance', [\App\Http\Controllers\Recruitment\ApplicationController::class, 'advance'])
            ->name('applications.advance');
        Route::patch('/applications/{application}/reject', [\App\Http\Controllers\Recruitment\ApplicationController::class, 'reject'])
            ->name('applications.reject');
        Route::patch('/applications/{application}/withdraw', [\App\Http\Controllers\Recruitment\ApplicationController::class, 'withdraw'])
            ->name('applications.withdraw');

        // ── Evaluation ────────────────────────────────────────────────────────
        Route::post('/applications/{application}/scores', [\App\Http\Controllers\Recruitment\EvaluationController::class, 'saveScores'])
            ->name('evaluations.scores');
        Route::post('/applications/{application}/interview', [\App\Http\Controllers\Recruitment\EvaluationController::class, 'scheduleInterview'])
            ->name('evaluations.interview.schedule');
        Route::patch('/applications/{application}/interview/{interview}/result', [\App\Http\Controllers\Recruitment\EvaluationController::class, 'recordInterviewResult'])
            ->name('evaluations.interview.result');
        Route::post('/applications/{application}/rank', [\App\Http\Controllers\Recruitment\EvaluationController::class, 'computeRanking'])
            ->name('evaluations.rank');
        Route::post('/vacancies/{jobVacancyId}/re-rank', [\App\Http\Controllers\Recruitment\EvaluationController::class, 'reRankVacancy'])
            ->name('evaluations.rerank');
        Route::patch('/applications/{application}/recommend', [\App\Http\Controllers\Recruitment\EvaluationController::class, 'recommend'])
            ->name('evaluations.recommend');

        // ── Placements & Onboarding ───────────────────────────────────────────
        Route::get('/placements', [\App\Http\Controllers\Recruitment\PlacementController::class, 'index'])
            ->name('placements.index');
        Route::get('/placements/{placement}', [\App\Http\Controllers\Recruitment\PlacementController::class, 'show'])
            ->name('placements.show');
        Route::post('/applications/{application}/approve', [\App\Http\Controllers\Recruitment\PlacementController::class, 'approve'])
            ->name('placements.approve');
        Route::post('/applications/{application}/disapprove', [\App\Http\Controllers\Recruitment\PlacementController::class, 'disapprove'])
            ->name('placements.disapprove');
        Route::patch('/placements/{placement}/tasks/{task}/complete', [\App\Http\Controllers\Recruitment\PlacementController::class, 'completeTask'])
            ->name('placements.tasks.complete');
        Route::patch('/placements/{placement}/tasks/{task}/skip', [\App\Http\Controllers\Recruitment\PlacementController::class, 'skipTask'])
            ->name('placements.tasks.skip');
        Route::patch('/placements/{placement}/tasks/{task}/assign', [\App\Http\Controllers\Recruitment\PlacementController::class, 'assignTask'])
            ->name('placements.tasks.assign');

        // ── Reports ───────────────────────────────────────────────────────────
        Route::get('/reports', [\App\Http\Controllers\Recruitment\RecruitmentReportController::class, 'index'])
            ->name('reports.index');

        // ── HRMPSB Member Management ──────────────────────────────────────────
        Route::get('/hrmpsb', [\App\Http\Controllers\Recruitment\HrmpsbController::class, 'index'])
            ->name('hrmpsb.index');
        Route::post('/hrmpsb/assign', [\App\Http\Controllers\Recruitment\HrmpsbController::class, 'assign'])
            ->name('hrmpsb.assign');
        Route::delete('/hrmpsb/{user}', [\App\Http\Controllers\Recruitment\HrmpsbController::class, 'remove'])
            ->name('hrmpsb.remove');
    });

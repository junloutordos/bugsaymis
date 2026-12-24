<?php

use Illuminate\Support\Facades\Route;

// ── PSGC Address Lookup (public geographic data, no auth required) ────────────
Route::prefix('api/psgc')->name('psgc.')->controller(\App\Http\Controllers\PSGCController::class)->group(function () {
    Route::get('regions',   'regions');
    Route::get('provinces', 'provinces');
    Route::get('cities',    'cities');
    Route::get('barangays', 'barangays');
});

Route::middleware(['auth'])->prefix('api/v1')->group(function () {
    // Reference data — grading options
    Route::get('/grading-options',                            [\App\Http\Controllers\ClassRecord\GradingOptionController::class, 'index'])->name('grading-options.index');
    Route::post('/grading-options',                           [\App\Http\Controllers\ClassRecord\GradingOptionController::class, 'store'])->name('grading-options.store');
    Route::put('/grading-options/{gradingOption}',            [\App\Http\Controllers\ClassRecord\GradingOptionController::class, 'update'])->name('grading-options.update');
    Route::put('/grading-options/{gradingOption}/categories', [\App\Http\Controllers\ClassRecord\GradingOptionController::class, 'updateCategories'])->name('grading-options.categories.update');
    Route::delete('/grading-options/{gradingOption}',         [\App\Http\Controllers\ClassRecord\GradingOptionController::class, 'destroy'])->name('grading-options.destroy');

    // Quarter final exam windows (WAT cap + schedule-day exemption)
    Route::get('/quarter-exam-windows',                          [\App\Http\Controllers\ClassRecord\QuarterExamWindowController::class, 'index'])->name('quarter-exam-windows.index');
    Route::put('/quarter-exam-windows',                          [\App\Http\Controllers\ClassRecord\QuarterExamWindowController::class, 'upsert'])->name('quarter-exam-windows.upsert');
    Route::delete('/quarter-exam-windows/{quarterExamWindow}',    [\App\Http\Controllers\ClassRecord\QuarterExamWindowController::class, 'destroy'])->name('quarter-exam-windows.destroy');
    Route::put('/school-year-quarters',                          [\App\Http\Controllers\ClassRecord\SchoolYearQuarterController::class, 'upsert'])->name('school-year-quarters.upsert');
    Route::delete('/school-year-quarters/{schoolYearQuarter}',   [\App\Http\Controllers\ClassRecord\SchoolYearQuarterController::class, 'destroy'])->name('school-year-quarters.destroy');

    // Teaching load pre-fill (must be before {classRecord} route)
    Route::get('/class-records/my-teaching-load', [\App\Http\Controllers\ClassRecord\ClassRecordController::class, 'myTeachingLoad'])->name('class-records.my-teaching-load');

    // Class Records CRUD + workflow
    Route::get('/class-records',                        [\App\Http\Controllers\ClassRecord\ClassRecordController::class, 'index'])->name('class-records.index');
    Route::post('/class-records',                       [\App\Http\Controllers\ClassRecord\ClassRecordController::class, 'store'])->name('class-records.store');
    Route::post('/class-records/bulk',                  [\App\Http\Controllers\ClassRecord\ClassRecordController::class, 'bulkStore'])->name('class-records.bulk-store');
    Route::post('/class-records/{classRecord}/join',    [\App\Http\Controllers\ClassRecord\ClassRecordController::class, 'join'])->name('class-records.join');
    Route::get('/class-records/{classRecord}/co-teacher-candidates', [\App\Http\Controllers\ClassRecord\ClassRecordController::class, 'coTeacherCandidates'])->name('class-records.co-teacher-candidates');
    Route::get('/class-records/{classRecord}',          [\App\Http\Controllers\ClassRecord\ClassRecordController::class, 'show'])->name('class-records.show');
    Route::put('/class-records/{classRecord}',          [\App\Http\Controllers\ClassRecord\ClassRecordController::class, 'update'])->name('class-records.update');
    Route::delete('/class-records/{classRecord}',       [\App\Http\Controllers\ClassRecord\ClassRecordController::class, 'destroy'])->name('class-records.destroy');
    Route::post('/class-records/{classRecord}/restore', [\App\Http\Controllers\ClassRecord\ClassRecordController::class, 'restore'])->name('class-records.restore');
    Route::post('/class-records/{classRecord}/submit',  [\App\Http\Controllers\ClassRecord\ClassRecordController::class, 'submit'])->name('class-records.submit');
    Route::post('/class-records/{classRecord}/check',   [\App\Http\Controllers\ClassRecord\ClassRecordController::class, 'check'])->name('class-records.check');
    Route::post('/class-records/{classRecord}/check-auh', [\App\Http\Controllers\ClassRecord\ClassRecordController::class, 'checkAsUnitHead'])->name('class-records.check-auh');
    Route::post('/class-records/{classRecord}/check-acidaa', [\App\Http\Controllers\ClassRecord\ClassRecordController::class, 'checkAsAcidaa'])->name('class-records.check-acidaa');
    Route::post('/class-records/{classRecord}/quarters/{q}/approval/submit', [\App\Http\Controllers\ClassRecord\ClassRecordQuarterApprovalController::class, 'submit'])->name('class-records.quarters.approval.submit');
    Route::post('/class-records/{classRecord}/quarters/{q}/approval/co-sign', [\App\Http\Controllers\ClassRecord\ClassRecordQuarterApprovalController::class, 'coSign'])->name('class-records.quarters.approval.co-sign');
    Route::post('/class-records/{classRecord}/quarters/{q}/approval/request-unlock', [\App\Http\Controllers\ClassRecord\ClassRecordQuarterApprovalController::class, 'requestUnlock'])->name('class-records.quarters.approval.request-unlock');
    Route::post('/class-records/{classRecord}/quarters/{q}/approval/emergency-unlock', [\App\Http\Controllers\ClassRecord\ClassRecordQuarterApprovalController::class, 'emergencyUnlock'])->name('class-records.quarters.approval.emergency-unlock');
    Route::post('/class-record-approvals/{approval}/approve', [\App\Http\Controllers\ClassRecord\ClassRecordQuarterApprovalController::class, 'approve'])->name('class-records.quarters.approval.approve');
    Route::post('/class-record-approvals/{approval}/return', [\App\Http\Controllers\ClassRecord\ClassRecordQuarterApprovalController::class, 'return'])->name('class-records.quarters.approval.return');
    Route::post('/class-record-approvals/{approval}/cancel', [\App\Http\Controllers\ClassRecord\ClassRecordQuarterApprovalController::class, 'cancel'])->name('class-records.quarters.approval.cancel');
    Route::post('/class-record-approvals/{approval}/reassign', [\App\Http\Controllers\ClassRecord\ClassRecordQuarterApprovalController::class, 'reassign'])->name('class-records.quarters.approval.reassign');

    // Quarter management
    Route::get('/class-records/{classRecord}/quarters/{q}',        [\App\Http\Controllers\ClassRecord\ClassRecordQuarterController::class, 'show'])->name('class-records.quarters.show');
    Route::post('/class-records/{classRecord}/quarters/{q}/lock',   [\App\Http\Controllers\ClassRecord\ClassRecordQuarterController::class, 'lock'])->name('class-records.quarters.lock');
    Route::post('/class-records/{classRecord}/quarters/{q}/unlock', [\App\Http\Controllers\ClassRecord\ClassRecordQuarterController::class, 'unlock'])->name('class-records.quarters.unlock');
    Route::put('/class-records/{classRecord}/quarters/{q}/grading-option', [\App\Http\Controllers\ClassRecord\ClassRecordQuarterController::class, 'setGradingOption'])->name('class-records.quarters.grading-option');
    Route::get('/class-records/{classRecord}/quarters/{q}/grades',  [\App\Http\Controllers\ClassRecord\ClassRecordQuarterController::class, 'grades'])->name('class-records.quarters.grades');

    // Assessments
    Route::get('/class-records/{classRecord}/quarters/{q}/assessments',                   [\App\Http\Controllers\ClassRecord\ClassRecordAssessmentController::class, 'index'])->name('class-records.assessments.index');
    Route::post('/class-records/{classRecord}/quarters/{q}/assessments',                   [\App\Http\Controllers\ClassRecord\ClassRecordAssessmentController::class, 'upsert'])->name('class-records.assessments.upsert');
    Route::post('/class-records/{classRecord}/quarters/{q}/assessments/plot',              [\App\Http\Controllers\ClassRecord\ClassRecordAssessmentController::class, 'plot'])->name('class-records.assessments.plot');
    Route::post('/class-records/{classRecord}/quarters/{q}/assessments/copy-from',        [\App\Http\Controllers\ClassRecord\ClassRecordAssessmentController::class, 'copyFrom'])->name('class-records.assessments.copy-from');
    Route::post('/class-records/{classRecord}/quarters/{q}/assessments/copy-from-record', [\App\Http\Controllers\ClassRecord\ClassRecordAssessmentController::class, 'copyFromRecord'])->name('class-records.assessments.copy-from-record');
    Route::post('/class-records/{classRecord}/quarters/{q}/assessments/apply-to-sections', [\App\Http\Controllers\ClassRecord\ClassRecordAssessmentController::class, 'applyToSections'])->name('class-records.assessments.apply-to-sections');
    Route::post('/class-records/{classRecord}/quarters/{q}/assessments/{assessment}/request-deletion', [\App\Http\Controllers\ClassRecord\ClassRecordAssessmentController::class, 'requestDeletion'])->name('class-records.assessments.request-deletion');
    Route::get('/class-records/{classRecord}/section-calendar', [\App\Http\Controllers\ClassRecord\ClassRecordAssessmentController::class, 'sectionCalendar'])->name('class-records.assessments.section-calendar');

    // Students
    Route::get('/class-records/{classRecord}/quarters/{q}/students/from-enrollment', [\App\Http\Controllers\ClassRecord\ClassRecordStudentController::class, 'fromEnrollment'])->name('class-records.students.from-enrollment');
    Route::put('/class-records/{classRecord}/cross-grade', [\App\Http\Controllers\ClassRecord\ClassRecordStudentController::class, 'setCrossGrade'])->name('class-records.cross-grade');
    Route::get('/class-records/{classRecord}/quarters/{q}/students/candidates', [\App\Http\Controllers\ClassRecord\ClassRecordStudentController::class, 'candidates'])->name('class-records.students.candidates');
    Route::get('/class-records/{classRecord}/quarters/{q}/students',          [\App\Http\Controllers\ClassRecord\ClassRecordStudentController::class, 'index'])->name('class-records.students.index');
    Route::post('/class-records/{classRecord}/quarters/{q}/students',         [\App\Http\Controllers\ClassRecord\ClassRecordStudentController::class, 'upsert'])->name('class-records.students.upsert');
    Route::get('/class-records/{classRecord}/quarters/{q}/students/template', [\App\Http\Controllers\ClassRecord\ClassRecordStudentController::class, 'template'])->name('class-records.students.template');
    Route::post('/class-records/{classRecord}/quarters/{q}/students/import',  [\App\Http\Controllers\ClassRecord\ClassRecordStudentController::class, 'import'])->name('class-records.students.import');
    Route::post('/class-records/{classRecord}/quarters/{q}/students/{classRecordStudent}/transfer', [\App\Http\Controllers\ClassRecord\ClassRecordStudentController::class, 'transfer'])->name('class-records.students.transfer');

    // Scores
    Route::get('/class-records/{classRecord}/quarters/{q}/scores',  [\App\Http\Controllers\ClassRecord\ClassRecordScoreController::class, 'index'])->name('class-records.scores.index');
    Route::post('/class-records/{classRecord}/quarters/{q}/scores', [\App\Http\Controllers\ClassRecord\ClassRecordScoreController::class, 'upsert'])->name('class-records.scores.upsert');

    // Attendance
    Route::get('/class-records/{classRecord}/quarters/{q}/attendance',              [\App\Http\Controllers\ClassRecord\ClassRecordAttendanceController::class, 'index'])->name('class-records.attendance.index');
    Route::post('/class-records/{classRecord}/quarters/{q}/attendance/dates',       [\App\Http\Controllers\ClassRecord\ClassRecordAttendanceController::class, 'storeDates'])->name('class-records.attendance.store-dates');
    Route::delete('/class-records/{classRecord}/quarters/{q}/attendance/dates/{attendanceDate}', [\App\Http\Controllers\ClassRecord\ClassRecordAttendanceController::class, 'destroyDate'])->name('class-records.attendance.destroy-date');
    Route::post('/class-records/{classRecord}/quarters/{q}/attendance/records',     [\App\Http\Controllers\ClassRecord\ClassRecordAttendanceController::class, 'upsert'])->name('class-records.attendance.upsert');
    Route::get('/class-records/{classRecord}/quarters/{q}/attendance/records/{attendanceRecord}/clinic-consultations', [\App\Http\Controllers\ClassRecord\ClassRecordAttendanceController::class, 'clinicConsultations'])->name('class-records.attendance.clinic-consultations');
    Route::post('/class-records/{classRecord}/quarters/{q}/attendance/records/{attendanceRecord}/excuse-via-clinic', [\App\Http\Controllers\ClassRecord\ClassRecordAttendanceController::class, 'excuseViaClinic'])->name('class-records.attendance.excuse-via-clinic');

    // Independent Learning Activity (ILA) — auto-generated from scheduled ILP periods
    Route::get('/class-records/{classRecord}/quarters/{q}/ila',              [\App\Http\Controllers\ClassRecord\ClassRecordIlaController::class, 'index'])->name('class-records.ila.index');
    Route::get('/class-records/{classRecord}/quarters/{q}/ila/pdf',          [\App\Http\Controllers\ClassRecord\ClassRecordIlaController::class, 'printPdf'])->name('class-records.ila.pdf');
    Route::post('/class-records/{classRecord}/quarters/{q}/ila/report/submit', [\App\Http\Controllers\ClassRecord\IlaMonitoringReportController::class, 'submit'])->name('class-records.ila.report.submit');
    Route::post('/class-records/{classRecord}/quarters/{q}/ila/dates',       [\App\Http\Controllers\ClassRecord\ClassRecordIlaController::class, 'storeDate'])->name('class-records.ila.store-date');
    Route::delete('/class-records/{classRecord}/quarters/{q}/ila/dates/{ilaDate}', [\App\Http\Controllers\ClassRecord\ClassRecordIlaController::class, 'destroyDate'])->name('class-records.ila.destroy-date');
    Route::patch('/class-records/{classRecord}/quarters/{q}/ila/dates/{ilaDate}/title', [\App\Http\Controllers\ClassRecord\ClassRecordIlaController::class, 'updateTitle'])->name('class-records.ila.update-title');
    Route::post('/class-records/{classRecord}/quarters/{q}/ila/records',     [\App\Http\Controllers\ClassRecord\ClassRecordIlaController::class, 'upsert'])->name('class-records.ila.upsert');
    Route::post('/class-records/{classRecord}/quarters/{q}/ila/dates/{ilaDate}/grade',   [\App\Http\Controllers\ClassRecord\ClassRecordIlaController::class, 'gradeDate'])->name('class-records.ila.grade-date');
    Route::delete('/class-records/{classRecord}/quarters/{q}/ila/dates/{ilaDate}/grade', [\App\Http\Controllers\ClassRecord\ClassRecordIlaController::class, 'ungradeDate'])->name('class-records.ila.ungrade-date');

    // Character Rating (CIM 4.6 §3.4) — subject teachers rate per quarter; SCM consolidates the mode
    Route::get('/class-records/{classRecord}/quarters/{q}/character-rating',           [\App\Http\Controllers\ClassRecord\ClassRecordCharacterRatingController::class, 'index'])->name('class-records.character-rating.index');
    Route::post('/class-records/{classRecord}/quarters/{q}/character-rating',          [\App\Http\Controllers\ClassRecord\ClassRecordCharacterRatingController::class, 'store'])->name('class-records.character-rating.store');
    Route::post('/class-records/{classRecord}/quarters/{q}/character-rating/fill',     [\App\Http\Controllers\ClassRecord\ClassRecordCharacterRatingController::class, 'fill'])->name('class-records.character-rating.fill');
    Route::post('/class-records/{classRecord}/quarters/{q}/character-rating/complete', [\App\Http\Controllers\ClassRecord\ClassRecordCharacterRatingController::class, 'complete'])->name('class-records.character-rating.complete');
    Route::post('/class-records/{classRecord}/quarters/{q}/character-rating/reopen',   [\App\Http\Controllers\ClassRecord\ClassRecordCharacterRatingController::class, 'reopen'])->name('class-records.character-rating.reopen');
    Route::get('/class-records/{classRecord}/quarters/{q}/character-rating/pdf',       [\App\Http\Controllers\ClassRecord\ClassRecordCharacterRatingController::class, 'pdf'])->name('class-records.character-rating.pdf');
    Route::get('/class-records/{classRecord}/quarters/{q}/character-rating/export',    [\App\Http\Controllers\ClassRecord\ClassRecordCharacterRatingController::class, 'export'])->name('class-records.character-rating.export');

    // Final grades

    // Export
    Route::get('/class-records/{classRecord}/quarters/{q}/export', [\App\Http\Controllers\ClassRecord\ClassRecordQuarterController::class, 'exportQuarter'])->name('class-records.quarters.export');
    Route::get('/class-records/{classRecord}/quarters/{q}/pdf',    [\App\Http\Controllers\ClassRecord\ClassRecordQuarterController::class, 'exportPdf'])->name('class-records.quarters.pdf');
    Route::get('/class-records/{classRecord}/quarters/{q}/export-csv', [\App\Http\Controllers\ClassRecord\ClassRecordQuarterController::class, 'exportCsv'])->name('class-records.quarters.export-csv');
    Route::get('/class-records/{classRecord}/export',              [\App\Http\Controllers\ClassRecord\ClassRecordQuarterController::class, 'exportAll'])->name('class-records.export');
});

/*
|--------------------------------------------------------------------------
| Learn Module (LMS) — Phase 1: Course Shell + Content
|--------------------------------------------------------------------------
*/
Route::middleware(['auth'])->prefix('learn')->name('learn.')->group(function () {
    Route::get('/', [\App\Http\Controllers\Learn\CourseController::class, 'index'])->name('index');

    // Must be registered before the {course} wildcard.
    Route::get('/file/{fileId}', [\App\Http\Controllers\Learn\FileController::class, 'show'])
        ->name('files.show')->where('fileId', '[a-zA-Z0-9_.=-]+');

    Route::get('/{course}', [\App\Http\Controllers\Learn\CourseController::class, 'show'])->name('show');
    Route::put('/{course}/syllabus', [\App\Http\Controllers\Learn\CourseController::class, 'updateSyllabus'])->name('syllabus.update');
    Route::patch('/{course}/status', [\App\Http\Controllers\Learn\CourseController::class, 'updateStatus'])->name('status.update');
    Route::put('/{course}/cover', [\App\Http\Controllers\Learn\CourseController::class, 'updateCover'])->name('cover.update');
    Route::get('/{course}/cover', [\App\Http\Controllers\Learn\CourseController::class, 'cover'])->name('cover.show');

    Route::post('/{course}/modules', [\App\Http\Controllers\Learn\ModuleController::class, 'store'])->name('modules.store');
    Route::put('/{course}/modules/reorder', [\App\Http\Controllers\Learn\ModuleController::class, 'reorder'])->name('modules.reorder');
    Route::put('/modules/{module}', [\App\Http\Controllers\Learn\ModuleController::class, 'update'])->name('modules.update');
    Route::patch('/modules/{module}/publish', [\App\Http\Controllers\Learn\ModuleController::class, 'togglePublish'])->name('modules.publish');
    Route::delete('/modules/{module}', [\App\Http\Controllers\Learn\ModuleController::class, 'destroy'])->name('modules.destroy');

    Route::post('/modules/{module}/items/page', [\App\Http\Controllers\Learn\ModuleItemController::class, 'storePage'])->name('items.store-page');
    Route::post('/modules/{module}/items/file', [\App\Http\Controllers\Learn\ModuleItemController::class, 'storeFile'])->name('items.store-file');
    Route::post('/modules/{module}/items/assignment', [\App\Http\Controllers\Learn\ModuleItemController::class, 'storeAssignment'])->name('items.store-assignment');
    Route::post('/modules/{module}/items/quiz', [\App\Http\Controllers\Learn\ModuleItemController::class, 'storeQuiz'])->name('items.store-quiz');
    Route::post('/modules/{module}/items/discussion', [\App\Http\Controllers\Learn\ModuleItemController::class, 'storeDiscussion'])->name('items.store-discussion');
    Route::get('/discussions/{discussion}', [\App\Http\Controllers\Learn\DiscussionController::class, 'show'])->name('discussions.show');
    Route::post('/discussions/{discussion}/posts', [\App\Http\Controllers\Learn\DiscussionPostController::class, 'store'])->name('discussion-posts.store');
    Route::put('/discussion-posts/{post}', [\App\Http\Controllers\Learn\DiscussionPostController::class, 'update'])->name('discussion-posts.update');
    Route::delete('/discussion-posts/{post}', [\App\Http\Controllers\Learn\DiscussionPostController::class, 'destroy'])->name('discussion-posts.destroy');
    Route::get('/discussions/{discussion}/grades', [\App\Http\Controllers\Learn\DiscussionGradingController::class, 'index'])->name('discussions.grades');
    Route::put('/discussions/{discussion}/grades/{student}', [\App\Http\Controllers\Learn\DiscussionGradingController::class, 'grade'])->name('discussions.grade');
    Route::put('/discussions/{discussion}/link', [\App\Http\Controllers\Learn\DiscussionClassRecordPushController::class, 'link'])->name('discussions.link');
    Route::post('/discussions/{discussion}/push', [\App\Http\Controllers\Learn\DiscussionClassRecordPushController::class, 'push'])->name('discussions.push');
    Route::post('/quizzes/{quiz}/questions', [\App\Http\Controllers\Learn\QuizQuestionController::class, 'store'])->name('quiz-questions.store');
    Route::put('/quiz-questions/{question}', [\App\Http\Controllers\Learn\QuizQuestionController::class, 'update'])->name('quiz-questions.update');
    Route::delete('/quiz-questions/{question}', [\App\Http\Controllers\Learn\QuizQuestionController::class, 'destroy'])->name('quiz-questions.destroy');
    Route::get('/quizzes/{quiz}/attempts', [\App\Http\Controllers\Learn\QuizGradingController::class, 'index'])->name('quizzes.attempts');
    Route::put('/quiz-attempt-answers/{answer}/grade', [\App\Http\Controllers\Learn\QuizGradingController::class, 'gradeEssay'])->name('quiz-attempt-answers.grade');
    Route::post('/quiz-attempts/{attempt}/reopen', [\App\Http\Controllers\Learn\QuizGradingController::class, 'reopen'])->name('quiz-attempts.reopen');
    Route::put('/quiz-question-bank/{item}', [\App\Http\Controllers\Learn\QuizQuestionBankController::class, 'update'])->name('quiz-question-bank.update');
    Route::delete('/quiz-question-bank/{item}', [\App\Http\Controllers\Learn\QuizQuestionBankController::class, 'destroy'])->name('quiz-question-bank.destroy');
    Route::put('/quizzes/{quiz}/link', [\App\Http\Controllers\Learn\QuizClassRecordPushController::class, 'link'])->name('quizzes.link');
    Route::post('/quizzes/{quiz}/push', [\App\Http\Controllers\Learn\QuizClassRecordPushController::class, 'push'])->name('quizzes.push');
    Route::get('/quizzes/{quiz}/analytics', [\App\Http\Controllers\Learn\QuizAnalyticsController::class, 'show'])->name('quizzes.analytics');
    Route::get('/{course}/quiz-trend', [\App\Http\Controllers\Learn\QuizAnalyticsController::class, 'courseTrend'])->name('course-trend');

    Route::get('/assignments/{assignment}/submissions', [\App\Http\Controllers\Learn\AssignmentGradingController::class, 'index'])->name('assignments.submissions');
    Route::put('/submissions/{submission}/grade', [\App\Http\Controllers\Learn\AssignmentGradingController::class, 'grade'])->name('submissions.grade');
    Route::post('/submissions/{submission}/reopen', [\App\Http\Controllers\Learn\AssignmentGradingController::class, 'reopen'])->name('submissions.reopen');
    Route::get('/submissions/{submission}/file', [\App\Http\Controllers\Learn\AssignmentGradingController::class, 'file'])->name('submissions.file');

    Route::put('/assignments/{assignment}/link', [\App\Http\Controllers\Learn\ClassRecordPushController::class, 'link'])->name('assignments.link');
    Route::post('/assignments/{assignment}/push', [\App\Http\Controllers\Learn\ClassRecordPushController::class, 'push'])->name('assignments.push');
    Route::put('/rubric-templates/{template}', [\App\Http\Controllers\Learn\RubricTemplateController::class, 'update'])->name('rubric-templates.update');
    Route::delete('/rubric-templates/{template}', [\App\Http\Controllers\Learn\RubricTemplateController::class, 'destroy'])->name('rubric-templates.destroy');
    Route::put('/modules/{module}/items/reorder', [\App\Http\Controllers\Learn\ModuleItemController::class, 'reorder'])->name('items.reorder');
    Route::patch('/items/{item}/publish', [\App\Http\Controllers\Learn\ModuleItemController::class, 'togglePublish'])->name('items.publish');
    Route::delete('/items/{item}', [\App\Http\Controllers\Learn\ModuleItemController::class, 'destroy'])->name('items.destroy');

    Route::post('/{course}/announcements', [\App\Http\Controllers\Learn\CourseAnnouncementController::class, 'store'])->name('announcements.store');
    Route::put('/announcements/{announcement}', [\App\Http\Controllers\Learn\CourseAnnouncementController::class, 'update'])->name('announcements.update');
    Route::delete('/announcements/{announcement}', [\App\Http\Controllers\Learn\CourseAnnouncementController::class, 'destroy'])->name('announcements.destroy');
});

/*
|--------------------------------------------------------------------------
| Document Verification — public, no auth required
|--------------------------------------------------------------------------
*/
// Employee Digital ID verification (public) — opaque 48-char token from the ID QR
Route::get('/verify/employee/{token}', [\App\Http\Controllers\DocumentVerificationController::class, 'showEmployee'])
    ->name('employee.verify')
    ->middleware('throttle:30,1')
    ->where('token', '[A-Za-z0-9]{48}');

// "This wasn't me" link from the signature-change alert email: signed + expiring, works signed out.
Route::get('/signature/lock/{user}', [\App\Http\Controllers\UserSignatureController::class, 'lockViaLink'])->middleware('throttle:10,1')->whereNumber('user')->name('signature.lock');

Route::post('/verify/pdf-check', [\App\Http\Controllers\PdfCheckController::class, 'check'])
    ->middleware('throttle:10,1')
    ->name('verify.pdf-check');

Route::get('/verify/{token}', [\App\Http\Controllers\DocumentVerificationController::class, 'show'])
    ->name('document.verify')
    ->middleware('throttle:30,1')
    ->where('token', '[0-9a-f\-]{36}');

Route::get('/verify/itjr/{itjrNo}', [\App\Http\Controllers\DocumentVerificationController::class, 'showItjr'])
    ->name('itjr.verify')
    ->middleware('throttle:30,1')
    ->where('itjrNo', '[0-9\-]+');

Route::get('/verify/issuance/{token}', [\App\Http\Controllers\DocumentVerificationController::class, 'showIssuance'])
    ->name('issuances.verify')
    ->middleware('throttle:30,1')
    ->where('token', '[0-9a-f\-]{36}');

Route::get('/verify/issuance/{token}/document', [\App\Http\Controllers\DocumentVerificationController::class, 'issuanceDocument'])
    ->name('issuances.verify.document')
    ->middleware('throttle:30,1')
    ->where('token', '[0-9a-f\-]{36}');

Route::get('/verify/coa/{token}', [\App\Http\Controllers\DocumentVerificationController::class, 'showCoa'])
    ->name('coa.verify')
    ->middleware('throttle:30,1')
    ->where('token', '[0-9a-f\-]{36}');

Route::get('/verify/coa/{token}/document', [\App\Http\Controllers\DocumentVerificationController::class, 'coaDocument'])
    ->name('coa.verify.document')
    ->middleware('throttle:30,1')
    ->where('token', '[0-9a-f\-]{36}');

Route::get('/verify/doc/{type}/{id}', [\App\Http\Controllers\DocumentVerificationController::class, 'showDocument'])
    ->name('document.verify.doc')
    ->middleware('throttle:30,1')
    ->whereIn('type', ['facility', 'vehicle', 'work-request', 'service', 'gatepass', 'leave', 'messengerial', 'alp-cycle', 'alp-document', 'alp-class-list', 'alp-officer', 'alp-report', 'alp-activity', 'class-record', 'class-record-quarter'])
    ->where('id', '[0-9]+');

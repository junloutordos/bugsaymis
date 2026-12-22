<?php

use App\Http\Controllers\HR\EmployeeDocumentController;
use Illuminate\Support\Facades\Route;

// ── My Hazard Pay (employee self-service; every action scoped to the owner) ───
Route::middleware(['auth', 'verified'])->prefix('my-hazard')->name('my-hazard.')->group(function () {
    $c = \App\Http\Controllers\HR\MyHazardController::class;

    Route::get('/', [$c, 'index'])->name('index');
    Route::get('/{statement}', [$c, 'show'])->name('show');
    Route::post('/{statement}/confirm', [$c, 'confirm'])->name('confirm');
    Route::post('/{statement}/concern', [$c, 'concern'])->name('concern');
    Route::post('/{statement}/reply', [$c, 'reply'])->name('reply');
    Route::get('/{statement}/evidence/{message}', [$c, 'evidence'])->name('evidence');
});

// ══════════════════════════════════════════════════════════════════════════════
// HR Module Routes
// ══════════════════════════════════════════════════════════════════════════════
// ── iHEAT — DOST Hazard Exposure Assessment Tool (self-assessment, committee review, reports) ──
Route::middleware(['auth', 'verified', 'iheat.access:view'])->prefix('iheat')->name('iheat.')->group(function () {
    $my = \App\Http\Controllers\IHeat\MyAssessmentController::class;

    Route::get('/', [$my, 'index'])->name('index');
    Route::get('/evidence/{assessment}', [$my, 'evidence'])->name('evidence');

    $review = \App\Http\Controllers\IHeat\ReviewController::class;
    Route::middleware('iheat.access:review')->prefix('review')->name('review.')->group(function () use ($review) {
        Route::get('/', [$review, 'index'])->name('index');
        Route::get('/{assessment}', [$review, 'show'])->name('show');
        Route::post('/{assessment}/begin', [$review, 'begin'])->name('begin');
        Route::post('/{assessment}/adjust', [$review, 'adjust'])->name('adjust');
        Route::post('/{assessment}/decide', [$review, 'decide'])->name('decide');
    });

    $reports = \App\Http\Controllers\IHeat\ReportController::class;
    Route::prefix('reports')->name('reports.')->group(function () use ($reports) {
        Route::get('/', [$reports, 'index'])->name('index');
        Route::get('/roster', [$reports, 'roster'])->name('roster');
        Route::post('/roster/{cycle}/sign', [$reports, 'signRoster'])->name('roster.sign');
        Route::get('/assessment/{assessment}', [$reports, 'assessment'])->name('assessment');
    });

    $admin = \App\Http\Controllers\IHeat\AdminController::class;
    Route::middleware('iheat.access:manage')->prefix('admin')->name('admin.')->group(function () use ($admin) {
        Route::get('/', [$admin, 'index'])->name('index');
        Route::post('/cycles', [$admin, 'storeCycle'])->name('cycles.store');
        Route::post('/cycles/{cycle}/close', [$admin, 'closeCycle'])->name('cycles.close');
        Route::put('/rubric', [$admin, 'updateRubric'])->name('rubric.update');
    });

    Route::middleware('iheat.access:self')->group(function () use ($my) {
        Route::post('/start', [$my, 'start'])->name('my.start');
        Route::put('/draft', [$my, 'draft'])->name('my.draft');
        Route::post('/submit', [$my, 'submit'])->name('my.submit');
        Route::put('/revise', [$my, 'revise'])->name('my.revise');
        Route::post('/restart', [$my, 'restart'])->name('my.restart');
        Route::post('/evidence', [$my, 'storeEvidence'])->name('my.evidence.store');
    });
});

// ── Hazard Pay (HR) ───────────────────────────────────────────────────────────
// hazard.view / hazard.manage permission, or a seat on the linked Hazard Allowance Committee.
Route::middleware(['auth', 'verified', 'hazard.access:view'])->prefix('hazard')->name('hazard.')->group(function () {
    $c = \App\Http\Controllers\HR\HazardController::class;

    Route::get('/', [$c, 'overview'])->name('overview');
    Route::get('/report', [$c, 'report'])->name('report');
    Route::get('/report/pdf', [$c, 'reportPdf'])->name('report.pdf');
    Route::get('/report/excel', [$c, 'reportExcel'])->name('report.excel');
    Route::get('/report/daily/{user}', [$c, 'reportDaily'])->name('report.daily');

    // Read-only DTR of the hazard roster — GET only, no write route exists here.
    Route::get('/dtr', [$c, 'dtrIndex'])->name('dtr.index');
    Route::get('/dtr/{user}', [$c, 'dtrShow'])->name('dtr.show');

    Route::get('/risk-levels', [$c, 'riskLevels'])->name('risk-levels');
    Route::get('/risk-levels/{user}/history', [$c, 'riskLevelHistory'])->name('risk-levels.history');

    Route::get('/review', [$c, 'reviews'])->name('review');
    Route::get('/committee', [$c, 'committee'])->name('committee');
    Route::get('/feedback', [\App\Http\Controllers\HR\HazardFeedbackController::class, 'index'])->name('feedback');

    Route::middleware('hazard.access:manage')->group(function () use ($c) {
        Route::post('/report/note/{user}', [$c, 'upsertNote'])->name('note');
        Route::post('/risk-levels/{user}', [$c, 'storeRiskLevel'])->name('risk-levels.store');
        Route::post('/review/submit', [$c, 'submitReview'])->name('review.submit');
        Route::post('/review/{review}/decide', [$c, 'decideReview'])->name('review.decide');
        Route::post('/review/{review}/reopen', [$c, 'reopenReview'])->name('review.reopen');

        // Employee review of the generated statements (before committee submission).
        $f = \App\Http\Controllers\HR\HazardFeedbackController::class;
        Route::post('/statements/publish', [$f, 'publish'])->name('statements.publish');
        Route::post('/statements/{review}/close', [$f, 'close'])->name('statements.close');
        Route::post('/statements/{review}/extend', [$f, 'extend'])->name('statements.extend');
        Route::post('/statements/{review}/remind', [$f, 'remind'])->name('statements.remind');
        Route::post('/statements/{review}/republish', [$f, 'republish'])->name('statements.republish');
        Route::post('/statements/{statement}/decide', [$f, 'decide'])->name('statements.decide');
        Route::post('/statements/{statement}/reply', [$f, 'reply'])->name('statements.reply');
        Route::post('/statements/{statement}/resend-email', [$f, 'resend'])->name('statements.resend');
    });

    Route::put('/committee/link', [$c, 'linkCommittee'])->middleware('hazard.access:link')->name('committee.link');
});

Route::middleware(['auth', 'verified'])->prefix('hr')->name('hr.')->group(function () {

    // ── Comprehensive HR Dashboard ────────────────────────────────────────────
    Route::get('/dashboard', [\App\Http\Controllers\HR\HRDashboardController::class, 'index'])
        ->middleware('permission:hr.dashboard.view')
        ->name('dashboard');

    // ── Employee Profiles ─────────────────────────────────────────────────────
    Route::get('/employees/{user}/profile', [\App\Http\Controllers\HR\EmployeeProfileController::class, 'show'])
        ->name('employees.profile.show');
    Route::put('/employees/{user}/profile', [\App\Http\Controllers\HR\EmployeeProfileController::class, 'update'])
        ->name('employees.profile.update');

    // ── Service Records ──────────────────────────────────────────────────────
    Route::get('/service-records', [\App\Http\Controllers\HR\ServiceRecordController::class, 'index'])
        ->name('service-records.index');
    Route::get('/service-records/my', [\App\Http\Controllers\HR\ServiceRecordController::class, 'my'])
        ->name('service-records.my');
    Route::get('/service-records/evidence/{evidence}', [\App\Http\Controllers\HR\ServiceRecordController::class, 'evidence'])
        ->name('service-records.evidence.show');
    Route::delete('/service-records/evidence/{evidence}', [\App\Http\Controllers\HR\ServiceRecordController::class, 'destroyEvidence'])
        ->name('service-records.evidence.destroy');
    Route::post('/service-records/entries/{entry}/evidence', [\App\Http\Controllers\HR\ServiceRecordController::class, 'storeEvidence'])
        ->name('service-records.evidence.store');
    Route::post('/service-records/entries/{entry}/verify', [\App\Http\Controllers\HR\ServiceRecordController::class, 'verify'])
        ->name('service-records.verify');
    Route::post('/service-records/entries/{entry}/supersede', [\App\Http\Controllers\HR\ServiceRecordController::class, 'supersede'])
        ->name('service-records.supersede');
    Route::delete('/service-records/actions/{action}', [\App\Http\Controllers\HR\ServiceRecordController::class, 'destroyAction'])
        ->name('service-records.actions.destroy');
    Route::get('/service-records/{user}/export.csv', [\App\Http\Controllers\HR\ServiceRecordController::class, 'export'])
        ->name('service-records.export');
    Route::get('/service-records/{user}', [\App\Http\Controllers\HR\ServiceRecordController::class, 'show'])
        ->name('service-records.show');
    Route::post('/service-records/{user}/entries', [\App\Http\Controllers\HR\ServiceRecordController::class, 'store'])
        ->name('service-records.store');
    Route::put('/service-records/{user}/entries/{entry}', [\App\Http\Controllers\HR\ServiceRecordController::class, 'update'])
        ->name('service-records.update');
    Route::post('/service-records/{user}/import-pds', [\App\Http\Controllers\HR\ServiceRecordController::class, 'importPds'])
        ->name('service-records.import-pds');
    Route::post('/service-records/{user}/actions', [\App\Http\Controllers\HR\ServiceRecordController::class, 'storeAction'])
        ->name('service-records.actions.store');

    // ── Substitutions ──────────────────────────────────────────────────────────
    Route::get('/substitutions', [\App\Http\Controllers\HR\SubstitutionController::class, 'index'])
        ->name('substitutions.index');
    Route::post('/substitutions', [\App\Http\Controllers\HR\SubstitutionController::class, 'store'])
        ->name('substitutions.store');
    Route::post('/substitutions/{substitution}/approve', [\App\Http\Controllers\HR\SubstitutionController::class, 'approve'])
        ->name('substitutions.approve');
    Route::post('/substitutions/{substitution}/reject', [\App\Http\Controllers\HR\SubstitutionController::class, 'reject'])
        ->name('substitutions.reject');
    Route::post('/substitutions/{substitution}/revoke', [\App\Http\Controllers\HR\SubstitutionController::class, 'revoke'])
        ->name('substitutions.revoke');
    Route::post('/substitutions/{substitution}/act-as', [\App\Http\Controllers\HR\ActingAsController::class, 'start'])
        ->name('substitutions.act-as.start');
    Route::post('/substitutions/act-as/exit', [\App\Http\Controllers\HR\ActingAsController::class, 'exit'])
        ->name('substitutions.act-as.exit');

    // ── Leave Applications ────────────────────────────────────────────────────
    Route::get('/leave', [\App\Http\Controllers\HR\LeaveApplicationController::class, 'index'])
        ->name('leave.index');
    Route::get('/leave/create', [\App\Http\Controllers\HR\LeaveApplicationController::class, 'create'])
        ->name('leave.create');
    Route::get('/leave/balance/check', [\App\Http\Controllers\HR\LeaveApplicationController::class, 'checkBalance'])
        ->name('leave.balance.check');
    Route::get('/leave-credits/my', [\App\Http\Controllers\HR\LeaveApplicationController::class, 'myCredits'])
        ->name('leave-credits.my');
    Route::post('/leave-credits/my/service-credits', [\App\Http\Controllers\HR\LeaveApplicationController::class, 'myServiceCreditsStore'])
        ->name('leave-credits.my.service-credits.store');
    Route::get('/leave/rules', [\App\Http\Controllers\HR\LeaveFilingRulesController::class, 'index'])
        ->name('leave.rules.index');
    Route::put('/leave/rules/{leaveType}', [\App\Http\Controllers\HR\LeaveFilingRulesController::class, 'update'])
        ->name('leave.rules.update');
    Route::get('/leave/filing-check', [\App\Http\Controllers\HR\LeaveApplicationController::class, 'filingCheck'])
        ->middleware('throttle:60,1')
        ->name('leave.filing-check');
    Route::post('/leave', [\App\Http\Controllers\HR\LeaveApplicationController::class, 'store'])
        ->name('leave.store');
    // Approved leave days that have DTR punches — HR confirms whether the leave stands.
    Route::middleware('permission:hr.leave.cancel.force')->group(function () {
        Route::get('/leave/punch-conflicts', [\App\Http\Controllers\HR\LeaveAttendanceConflictController::class, 'index'])
            ->name('leave.punch-conflicts.index');
        Route::post('/leave/punch-conflicts/cancel', [\App\Http\Controllers\HR\LeaveAttendanceConflictController::class, 'cancel'])
            ->name('leave.punch-conflicts.cancel');
        Route::post('/leave/punch-conflicts/dismiss', [\App\Http\Controllers\HR\LeaveAttendanceConflictController::class, 'dismiss'])
            ->name('leave.punch-conflicts.dismiss');
    });
    // Who is on leave + open recalls (Director: campus; Division Chief: own division). Before the {leaveApplication} wildcard.
    Route::get('/leave/monitor', [\App\Http\Controllers\HR\LeaveMonitorController::class, 'index'])
        ->name('leave.monitor');
    Route::get('/leave/{leaveApplication}', [\App\Http\Controllers\HR\LeaveApplicationController::class, 'show'])
        ->name('leave.show');
    Route::get('/leave/{leaveApplication}/edit', [\App\Http\Controllers\HR\LeaveApplicationController::class, 'edit'])
        ->name('leave.edit');
    Route::put('/leave/{leaveApplication}', [\App\Http\Controllers\HR\LeaveApplicationController::class, 'update'])
        ->name('leave.update');
    Route::post('/leave/{leaveApplication}/approve', [\App\Http\Controllers\HR\LeaveApplicationController::class, 'approve'])
        ->name('leave.approve');
    Route::post('/leave/{leaveApplication}/resign', [\App\Http\Controllers\HR\LeaveApplicationController::class, 'resign'])
        ->name('leave.resign');
    Route::post('/leave/{leaveApplication}/cancel', [\App\Http\Controllers\HR\LeaveApplicationController::class, 'requestCancellation'])
        ->name('leave.cancel.request');
    Route::post('/leave/{leaveApplication}/cancel/withdraw', [\App\Http\Controllers\HR\LeaveApplicationController::class, 'withdrawCancellation'])
        ->name('leave.cancel.withdraw');
    Route::post('/leave/{leaveApplication}/cancel/decide', [\App\Http\Controllers\HR\LeaveApplicationController::class, 'decideCancellation'])
        ->name('leave.cancel.decide');
    // Recall of approved leave for exigency of service (chief recommends, Campus Director decides).
    Route::post('/leave/{leaveApplication}/recalls', [\App\Http\Controllers\HR\LeaveRecallController::class, 'store'])
        ->name('leave.recalls.store');
    Route::post('/leave/recalls/{recall}/withdraw', [\App\Http\Controllers\HR\LeaveRecallController::class, 'withdraw'])
        ->name('leave.recalls.withdraw');
    Route::post('/leave/recalls/{recall}/decide', [\App\Http\Controllers\HR\LeaveRecallController::class, 'decide'])
        ->name('leave.recalls.decide');
    Route::post('/leave/recalls/{recall}/acknowledge', [\App\Http\Controllers\HR\LeaveRecallController::class, 'acknowledge'])
        ->name('leave.recalls.acknowledge');
    Route::get('/leave/recalls/{recall}/memo', [\App\Http\Controllers\HR\LeaveRecallController::class, 'memo'])
        ->name('leave.recalls.memo');
    Route::get('/leave/{leaveApplication}/print', [\App\Http\Controllers\HR\LeaveApplicationController::class, 'printForm'])
        ->name('leave.print');
    Route::get('/leave/{leaveApplication}/document', [\App\Http\Controllers\HR\LeaveApplicationController::class, 'document'])
        ->name('leave.document');

    // ── Legacy Leave Import (HR only) ────────────────────────────────────────
    Route::get('/leave/legacy-import', [\App\Http\Controllers\HR\LegacyLeaveImportController::class, 'index'])
        ->name('leave.legacy-import.index');
    Route::post('/leave/legacy-import', [\App\Http\Controllers\HR\LegacyLeaveImportController::class, 'store'])
        ->name('leave.legacy-import.store');

    // ── Leave Credit Administration (HR only) ─────────────────────────────────
    Route::get('/leave-credits/initialize', [\App\Http\Controllers\HR\LeaveCreditAdminController::class, 'initializeIndex'])
        ->name('leave-credits.initialize');
    Route::post('/leave-credits/initialize', [\App\Http\Controllers\HR\LeaveCreditAdminController::class, 'initializeStore'])
        ->name('leave-credits.initialize.store');

    Route::get('/leave-credits/adjust', [\App\Http\Controllers\HR\LeaveCreditAdminController::class, 'adjustIndex'])
        ->name('leave-credits.adjust');
    Route::post('/leave-credits/adjust', [\App\Http\Controllers\HR\LeaveCreditAdminController::class, 'adjustStore'])
        ->name('leave-credits.adjust.store');

    Route::get('/leave-credits/service-credits', [\App\Http\Controllers\HR\LeaveCreditAdminController::class, 'serviceCreditsIndex'])
        ->name('leave-credits.service-credits');
    Route::post('/leave-credits/service-credits/{record}/approve', [\App\Http\Controllers\HR\LeaveCreditAdminController::class, 'serviceCreditsApprove'])
        ->name('leave-credits.service-credits.approve');
    Route::post('/leave-credits/service-credits/{record}/reject', [\App\Http\Controllers\HR\LeaveCreditAdminController::class, 'serviceCreditsReject'])
        ->name('leave-credits.service-credits.reject');

    // ── Lates & Undertime deductions (HR) ─────────────────────────────────────
    Route::get('/leave-credits/tardiness', [\App\Http\Controllers\HR\LeaveTardinessController::class, 'index'])
        ->name('leave-credits.tardiness');
    Route::post('/leave-credits/tardiness/prepare', [\App\Http\Controllers\HR\LeaveTardinessController::class, 'prepare'])
        ->name('leave-credits.tardiness.prepare');
    Route::post('/leave-credits/tardiness/post', [\App\Http\Controllers\HR\LeaveTardinessController::class, 'post'])
        ->name('leave-credits.tardiness.post');
    Route::patch('/leave-credits/tardiness/lines/{line}', [\App\Http\Controllers\HR\LeaveTardinessController::class, 'updateLine'])
        ->name('leave-credits.tardiness.lines.update');
    Route::post('/leave-credits/tardiness/{deduction}/salary', [\App\Http\Controllers\HR\LeaveTardinessController::class, 'setSalary'])
        ->name('leave-credits.tardiness.salary');
    Route::post('/leave-credits/tardiness/{deduction}/void', [\App\Http\Controllers\HR\LeaveTardinessController::class, 'void'])
        ->name('leave-credits.tardiness.void');
    Route::get('/leave-credits/tardiness/export', [\App\Http\Controllers\HR\LeaveTardinessController::class, 'export'])
        ->name('leave-credits.tardiness.export');

    Route::get('/leave-credits/ledger/{user}', [\App\Http\Controllers\HR\LeaveCreditAdminController::class, 'ledger'])
        ->name('leave-credits.ledger');

    // ── Leave Credit Reports ───────────────────────────────────────────────────
    Route::get('/reports/leave-credits/ledger', [\App\Http\Controllers\HR\LeaveCreditReportController::class, 'ledger'])
        ->name('reports.leave-credits.ledger');
    Route::get('/reports/leave-credits/accrual', [\App\Http\Controllers\HR\LeaveCreditReportController::class, 'accrual'])
        ->name('reports.leave-credits.accrual');
    Route::get('/reports/leave-credits/utilization', [\App\Http\Controllers\HR\LeaveCreditReportController::class, 'utilization'])
        ->name('reports.leave-credits.utilization');
    Route::get('/reports/leave-credits/habitual-tardiness', [\App\Http\Controllers\HR\LeaveCreditReportController::class, 'habitualTardiness'])
        ->name('reports.leave-credits.habitual-tardiness');

    // ── Holidays ──────────────────────────────────────────────────────────────
    Route::get('/holidays', [\App\Http\Controllers\HR\HolidayController::class, 'index'])
        ->name('holidays.index');
    Route::post('/holidays', [\App\Http\Controllers\HR\HolidayController::class, 'store'])
        ->name('holidays.store');
    Route::put('/holidays/{holiday}', [\App\Http\Controllers\HR\HolidayController::class, 'update'])
        ->name('holidays.update');
    Route::delete('/holidays/{holiday}', [\App\Http\Controllers\HR\HolidayController::class, 'destroy'])
        ->name('holidays.destroy');

    // ── Biometric Logs ────────────────────────────────────────────────────────
    Route::get('/biometric', [\App\Http\Controllers\HR\BiometricLogController::class, 'index'])
        ->name('biometric.index');
    Route::post('/biometric/upload', [\App\Http\Controllers\HR\BiometricLogController::class, 'upload'])
        ->name('biometric.upload');
    Route::post('/biometric/{log}/resolve', [\App\Http\Controllers\HR\BiometricLogController::class, 'resolve'])
        ->name('biometric.resolve');

    // ── Attendance Monitoring ─────────────────────────────────────────────────
    Route::middleware('permission:hr.attendance.monitor')->group(function () {
        Route::get('/attendance-monitoring', [\App\Http\Controllers\HR\AttendanceMonitoringController::class, 'index'])
            ->name('attendance-monitoring.index');
    });

    // ── My DTR (employee self-service) ───────────────────────────────────────
    Route::get('/my-dtr', [\App\Http\Controllers\HR\DtrRecordController::class, 'myDtr'])
        ->name('my-dtr.index');
    Route::get('/my-dtr/checklist', [\App\Http\Controllers\HR\DtrRecordController::class, 'myDtrChecklist'])
        ->name('my-dtr.checklist');
    Route::patch('/my-dtr/{record}/penned', [\App\Http\Controllers\HR\DtrRecordController::class, 'myPenned'])
        ->name('my-dtr.penned');
    Route::post('/my-dtr/submit-penned', [\App\Http\Controllers\HR\DtrRecordController::class, 'submitPenned'])
        ->name('my-dtr.submit-penned');
    Route::post('/my-dtr/file-printed', [\App\Http\Controllers\HR\DtrRecordController::class, 'filePrinted'])
        ->name('my-dtr.file-printed');
    Route::post('/my-dtr/generate-advance', [\App\Http\Controllers\HR\DtrRecordController::class, 'myGenerateAdvance'])
        ->name('my-dtr.generate-advance');

    // ── DTR period submissions (HR actions) ──────────────────────────────────
    Route::prefix('dtr-submissions')->name('dtr-submissions.')->group(function () {
        $c = \App\Http\Controllers\HR\DtrSubmissionController::class;
        Route::get('/', [$c, 'index'])->name('index');
        Route::post('/remind', [$c, 'remind'])->name('remind');
        Route::post('/lock', [$c, 'lock'])->name('lock');
        Route::post('/bulk-lock', [$c, 'bulkLock'])->name('bulk-lock');
        Route::post('/bulk-unlock', [$c, 'bulkUnlock'])->name('bulk-unlock');
        Route::put('/settings/{group}', [$c, 'settings'])->name('settings');
        Route::post('/{submission}/approve', [$c, 'approve'])->whereNumber('submission')->name('approve');
        Route::post('/{submission}/unlock', [$c, 'unlock'])->whereNumber('submission')->name('unlock');
        Route::patch('/{submission}/adjust', [$c, 'adjust'])->whereNumber('submission')->name('adjust');
        Route::post('/{submission}/printed-receipt', [$c, 'recordReceipt'])->whereNumber('submission')->name('printed-receipt');
        Route::delete('/{submission}/printed-receipt', [$c, 'clearReceipt'])->whereNumber('submission')->name('printed-receipt.clear');
    });

    // ── DTR Records ───────────────────────────────────────────────────────────
    Route::get('/dtr', [\App\Http\Controllers\HR\DtrRecordController::class, 'index'])
        ->name('dtr.index');
    Route::get('/dtr/{user}/show', [\App\Http\Controllers\HR\DtrRecordController::class, 'show'])
        ->name('dtr.show');
    Route::post('/dtr/generate', [\App\Http\Controllers\HR\DtrRecordController::class, 'generate'])
        ->name('dtr.generate');
    Route::patch('/dtr/{record}/edit', [\App\Http\Controllers\HR\DtrRecordController::class, 'edit'])
        ->name('dtr.edit');
    Route::patch('/dtr/{record}/lock', [\App\Http\Controllers\HR\DtrRecordController::class, 'lock'])
        ->name('dtr.lock');
    Route::post('/dtr/{user}/recompute', [\App\Http\Controllers\HR\DtrRecordController::class, 'recompute'])
        ->name('dtr.recompute');
    Route::post('/dtr/{user}/unlock-penned', [\App\Http\Controllers\HR\DtrRecordController::class, 'unlockPenned'])
        ->name('dtr.unlock-penned');
    Route::post('/dtr/{user}/approve-penned', [\App\Http\Controllers\HR\DtrRecordController::class, 'approvePenned'])
        ->name('dtr.approve-penned');
    Route::patch('/dtr/{record}/penned', [\App\Http\Controllers\HR\DtrRecordController::class, 'penned'])
        ->name('dtr.penned');
    Route::get('/dtr/print-batch', [\App\Http\Controllers\HR\DtrRecordController::class, 'printBatch'])
        ->name('dtr.print.batch');
    Route::get('/dtr/{user}/print', [\App\Http\Controllers\HR\DtrRecordController::class, 'printCsc'])
        ->name('dtr.print');
    Route::get('/dtr/{user}/checklist', [\App\Http\Controllers\HR\DtrRecordController::class, 'printChecklist'])
        ->name('dtr.checklist');
    // Hazard Pay moved to its own module (/hazard); keep the old entry point working.
    Route::get('/dtr/hazard-report', fn (\Illuminate\Http\Request $request) => redirect()->route('hazard.report', $request->query()))
        ->name('dtr.hazard-report');

    // ── Work Schedules — HR Admin ─────────────────────────────────────────────
    Route::get('/schedules', [\App\Http\Controllers\HR\EmployeeScheduleController::class, 'index'])
        ->name('schedules.index');
    Route::post('/schedules/presets', [\App\Http\Controllers\HR\EmployeeScheduleController::class, 'storePreset'])
        ->name('schedules.presets.store');
    Route::put('/schedules/presets/{preset}', [\App\Http\Controllers\HR\EmployeeScheduleController::class, 'updatePreset'])
        ->name('schedules.presets.update');
    Route::delete('/schedules/presets/{preset}', [\App\Http\Controllers\HR\EmployeeScheduleController::class, 'destroyPreset'])
        ->name('schedules.presets.destroy');
    Route::post('/schedules/assign', [\App\Http\Controllers\HR\EmployeeScheduleController::class, 'assign'])
        ->name('schedules.assign');
    Route::post('/schedules/{schedule}/approve', [\App\Http\Controllers\HR\EmployeeScheduleController::class, 'approveSubmission'])
        ->name('schedules.approve');
    Route::post('/schedules/{schedule}/reject', [\App\Http\Controllers\HR\EmployeeScheduleController::class, 'rejectSubmission'])
        ->name('schedules.reject');

    // ── Work Schedules — Employee Self-Service ────────────────────────────────
    Route::get('/schedules/my', [\App\Http\Controllers\HR\EmployeeScheduleController::class, 'mySchedule'])
        ->name('schedules.my');
    Route::post('/schedules/submit', [\App\Http\Controllers\HR\EmployeeScheduleController::class, 'submit'])
        ->name('schedules.submit');
    Route::delete('/schedules/{schedule}/cancel', [\App\Http\Controllers\HR\EmployeeScheduleController::class, 'cancelSubmission'])
        ->name('schedules.cancel');

    // ── Employee 201 Files ──────────────────────────────────────────────────────
    Route::get('/201-files', [EmployeeDocumentController::class, 'listEmployees'])
        ->name('twoohone.index');
    Route::get('/employees/{user}/documents', [EmployeeDocumentController::class, 'index'])
        ->name('employees.documents.index');
    Route::post('/employees/{user}/documents', [EmployeeDocumentController::class, 'store'])
        ->name('employees.documents.store');
    Route::delete('/documents/{employeeDocument}', [EmployeeDocumentController::class, 'destroy'])
        ->name('employees.documents.destroy');
    Route::get('/documents/{employeeDocument}/download', [EmployeeDocumentController::class, 'download'])
        ->name('employees.documents.download');

    // ── HR Document Requests ──────────────────────────────────────────────────
    Route::get('/document-requests', [\App\Http\Controllers\HR\HrDocumentRequestController::class, 'index'])
        ->name('document-requests.index');
    Route::post('/document-requests', [\App\Http\Controllers\HR\HrDocumentRequestController::class, 'store'])
        ->name('document-requests.store');
    Route::get('/document-requests/manage', [\App\Http\Controllers\HR\HrDocumentRequestController::class, 'manage'])
        ->name('document-requests.manage');
    Route::get('/document-requests/issued/{issuedDocument}/download', [\App\Http\Controllers\HR\HrDocumentRequestController::class, 'download'])
        ->name('document-requests.download');
    Route::get('/document-requests/attachments/{attachment}', [\App\Http\Controllers\HR\HrDocumentRequestController::class, 'attachment'])
        ->name('document-requests.attachments.download');
    Route::get('/document-requests/{documentRequest}', [\App\Http\Controllers\HR\HrDocumentRequestController::class, 'show'])
        ->name('document-requests.show');
    Route::post('/document-requests/{documentRequest}/cancel', [\App\Http\Controllers\HR\HrDocumentRequestController::class, 'cancel'])
        ->name('document-requests.cancel');
    Route::post('/document-requests/{documentRequest}/resubmit', [\App\Http\Controllers\HR\HrDocumentRequestController::class, 'resubmit'])
        ->name('document-requests.resubmit');
    Route::post('/document-requests/{documentRequest}/start', [\App\Http\Controllers\HR\HrDocumentRequestController::class, 'start'])
        ->name('document-requests.start');
    Route::post('/document-requests/{documentRequest}/prepare', [\App\Http\Controllers\HR\HrDocumentRequestController::class, 'prepare'])
        ->name('document-requests.prepare');
    Route::post('/document-requests/{documentRequest}/return', [\App\Http\Controllers\HR\HrDocumentRequestController::class, 'returnToEmployee'])
        ->name('document-requests.return');
    Route::post('/document-requests/{documentRequest}/reject', [\App\Http\Controllers\HR\HrDocumentRequestController::class, 'reject'])
        ->name('document-requests.reject');
    Route::post('/document-requests/{documentRequest}/route-to-ocd', [\App\Http\Controllers\HR\HrDocumentRequestController::class, 'routeToOcd'])
        ->name('document-requests.route-to-ocd');
    Route::post('/document-requests/{documentRequest}/issue', [\App\Http\Controllers\HR\HrDocumentRequestController::class, 'issue'])
        ->name('document-requests.issue');
    Route::put('/document-request-types/{requestType}', [\App\Http\Controllers\HR\HrDocumentRequestController::class, 'updateType'])
        ->name('document-request-types.update');
});

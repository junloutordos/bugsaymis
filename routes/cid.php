<?php

use App\Http\Controllers\CID\CompetitionController;
use App\Http\Controllers\CID\MyTeacherEvaluationController;
use App\Http\Controllers\CID\MyFollowUpController;
use App\Http\Controllers\CID\TeacherEvaluationFollowUpController;
use App\Http\Controllers\CID\UnitFollowUpController;
use App\Http\Controllers\CID\TeacherEvaluationFormController;
use App\Http\Controllers\CID\TeacherEvaluationMonitoringController;
use App\Http\Controllers\CID\TeacherEvaluationDeliveryController;
use App\Http\Controllers\CID\UnitTeacherEvaluationController;
use App\Http\Controllers\CID\TeacherEvaluationPeriodController;
use App\Http\Controllers\CID\TeacherEvaluationReleaseController;
use App\Http\Controllers\CID\TeacherEvaluationReportController;
use App\Http\Controllers\CID\TeacherEvaluationResultController;
use App\Http\Controllers\CidDashboardController;
use App\Http\Controllers\AttendanceCutExemptionController;
use App\Http\Controllers\SchoolCalendarController;
use Illuminate\Support\Facades\Route;

// Academic Calendar (holidays / class suspensions) — feeds
// SchoolCalendarService, consumed by the Homeroom Attendance schedule-driven
// subject-attendance sync and the monthly Record on Attendance and
// Punctuality's school-days count.
Route::middleware(['auth', 'permission:academic-calendar.manage'])
    ->prefix('academic-calendar')
    ->name('academic-calendar.')
    ->group(function () {
        Route::get('/',            [SchoolCalendarController::class, 'index'])->name('index');
        Route::post('/',           [SchoolCalendarController::class, 'store'])->name('store');
        Route::post('/exemptions',                [AttendanceCutExemptionController::class, 'store'])->name('exemptions.store');
        Route::delete('/exemptions/{exemption}',  [AttendanceCutExemptionController::class, 'destroy'])->name('exemptions.destroy');
        Route::delete('/{event}',  [SchoolCalendarController::class, 'destroy'])->name('destroy');
    });

Route::middleware(['auth', 'permission:cid.dashboard'])
    ->prefix('cid')
    ->name('cid.')
    ->group(function () {
        Route::get('/dashboard',              [CidDashboardController::class, 'index'])->name('dashboard.index');
        Route::get('/dashboard/events',       [CidDashboardController::class, 'events'])->name('dashboard.events');
        Route::post('/dashboard',             [CidDashboardController::class, 'store'])->name('dashboard.store');
        Route::put('/dashboard/{schedule}',   [CidDashboardController::class, 'update'])->name('dashboard.update');
        Route::delete('/dashboard/{schedule}',[CidDashboardController::class, 'destroy'])->name('dashboard.destroy');
    });

// Competitions & Winnings — employees log competition participation/awards for
// themselves and for the students they coach. Per-record edit/delete checks
// (creator or cid.competitions.manage) live in CompetitionController.
Route::middleware(['auth', 'permission:cid.competitions.view|cid.competitions.manage'])
    ->prefix('cid/competitions')
    ->name('cid.competitions.')
    ->group(function () {
        Route::get('/',                 [CompetitionController::class, 'index'])->name('index');
        Route::get('/students/search',  [CompetitionController::class, 'searchStudents'])->name('students.search');
        Route::post('/',                [CompetitionController::class, 'store'])->name('store');
        Route::put('/{competition}',    [CompetitionController::class, 'update'])->name('update');
        Route::delete('/{competition}', [CompetitionController::class, 'destroy'])->name('destroy');
    });

// Student Evaluation of Teaching Performance (CID-17) — CID workspace.
Route::middleware(['auth', 'permission:cid.teacher-eval.manage'])
    ->prefix('cid/teacher-evaluations')
    ->name('cid.teacher-evaluations.')
    ->group(function () {
        Route::get('/',                   [TeacherEvaluationPeriodController::class, 'index'])->name('index');
        Route::post('/',                  [TeacherEvaluationPeriodController::class, 'store'])->name('store');
        Route::get('/{period}',           [TeacherEvaluationPeriodController::class, 'show'])->name('show')->whereNumber('period');
        Route::put('/{period}',           [TeacherEvaluationPeriodController::class, 'update'])->name('update')->whereNumber('period');
        Route::put('/{period}/campus-only', [TeacherEvaluationPeriodController::class, 'campusOnly'])->name('campus-only')->whereNumber('period');
        Route::post('/{period}/open',     [TeacherEvaluationPeriodController::class, 'open'])->name('open')->whereNumber('period');
        Route::post('/{period}/close',    [TeacherEvaluationPeriodController::class, 'close'])->name('close')->whereNumber('period');
        Route::post('/{period}/reopen',   [TeacherEvaluationPeriodController::class, 'reopen'])->name('reopen')->whereNumber('period');
        Route::post('/{period}/sync',     [TeacherEvaluationPeriodController::class, 'sync'])->name('sync')->whereNumber('period');
        Route::get('/{period}/monitoring',                      [TeacherEvaluationMonitoringController::class, 'data'])->name('monitoring')->whereNumber('period');
        Route::post('/{period}/tasks/{task}/excuse',            [TeacherEvaluationMonitoringController::class, 'excuse'])->name('tasks.excuse')->whereNumber(['period', 'task']);
        Route::post('/{period}/tasks/{task}/unexcuse',          [TeacherEvaluationMonitoringController::class, 'unexcuse'])->name('tasks.unexcuse')->whereNumber(['period', 'task']);
        Route::post('/{period}/students/{student}/excuse',      [TeacherEvaluationMonitoringController::class, 'excuseStudent'])->name('students.excuse')->whereNumber(['period', 'student']);
        Route::post('/{period}/students/{student}/late-grant',  [TeacherEvaluationMonitoringController::class, 'grantLate'])->name('students.late-grant')->whereNumber(['period', 'student']);
        Route::post('/{period}/late-grants/{grant}/revoke',     [TeacherEvaluationMonitoringController::class, 'revokeLate'])->name('late-grants.revoke')->whereNumber(['period', 'grant']);
        Route::post('/{period}/finalize', [TeacherEvaluationPeriodController::class, 'finalize'])->name('finalize')->whereNumber('period');
        Route::get('/{period}/results',   [TeacherEvaluationResultController::class, 'index'])->name('results')->whereNumber('period');
        Route::post('/{period}/release', [TeacherEvaluationReleaseController::class, 'store'])->name('release')->whereNumber('period');
        Route::get('/{period}/deliveries',  [TeacherEvaluationDeliveryController::class, 'index'])->name('deliveries')->whereNumber('period');
        Route::post('/{period}/deliveries/{delivery}/resend', [TeacherEvaluationDeliveryController::class, 'resend'])->name('deliveries.resend')->whereNumber(['period', 'delivery']);
        Route::get('/{period}/results/{result}',                      [TeacherEvaluationResultController::class, 'show'])->name('results.show')->whereNumber(['period', 'result']);
        Route::post('/{period}/results/{result}/comments/{handle}', [TeacherEvaluationResultController::class, 'moderate'])->name('results.comments')->whereNumber(['period', 'result'])->where('handle', '[A-Za-z0-9]+');
        Route::post('/{period}/results/{result}/remarks/draft',       [TeacherEvaluationResultController::class, 'draftRemarks'])->name('results.remarks.draft')->whereNumber(['period', 'result']);
        Route::put('/{period}/results/{result}/remarks',              [TeacherEvaluationResultController::class, 'saveRemarks'])->name('results.remarks.save')->whereNumber(['period', 'result']);
        Route::post('/{period}/results/{result}/remarks/approve',     [TeacherEvaluationResultController::class, 'approveRemarks'])->name('results.remarks.approve')->whereNumber(['period', 'result']);
        Route::get('/{period}/reports/result/{result}',            [TeacherEvaluationReportController::class, 'result'])->name('reports.result')->whereNumber(['period', 'result']);
        Route::get('/{period}/reports/summary/{teacher}',          [TeacherEvaluationReportController::class, 'summary'])->name('reports.summary')->whereNumber(['period', 'teacher']);
        Route::get('/{period}/reports/consolidated/{format}',      [TeacherEvaluationReportController::class, 'consolidated'])->name('reports.consolidated')->whereNumber('period')->where('format', 'pdf|xlsx');
        Route::get('/{period}/reports/summary-xlsx',               [TeacherEvaluationReportController::class, 'summaryXlsx'])->name('reports.summary-xlsx')->whereNumber('period');
        Route::get('/{period}/reports/completion/{format}',        [TeacherEvaluationReportController::class, 'completion'])->name('reports.completion')->whereNumber('period')->where('format', 'pdf|xlsx');
        Route::get('/{period}/followup',                           [TeacherEvaluationFollowUpController::class, 'board'])->name('followup')->whereNumber('period');
        Route::get('/{period}/followup/{teacher}',                 [TeacherEvaluationFollowUpController::class, 'detail'])->name('followup.detail')->whereNumber(['period', 'teacher']);
        Route::post('/{period}/conferences/{conference}/schedule', [TeacherEvaluationFollowUpController::class, 'schedule'])->name('conferences.schedule')->whereNumber(['period', 'conference']);
        Route::post('/{period}/conferences/{conference}/record',   [TeacherEvaluationFollowUpController::class, 'record'])->name('conferences.record')->whereNumber(['period', 'conference']);
        Route::post('/{period}/conferences/{conference}/cancel',   [TeacherEvaluationFollowUpController::class, 'cancel'])->name('conferences.cancel')->whereNumber(['period', 'conference']);
        Route::post('/{period}/plans/{plan}/approve',              [TeacherEvaluationFollowUpController::class, 'approve'])->name('plans.approve')->whereNumber(['period', 'plan']);
        Route::post('/{period}/plans/{plan}/return',               [TeacherEvaluationFollowUpController::class, 'returnPlan'])->name('plans.return')->whereNumber(['period', 'plan']);
        Route::get('/{period}/filing',                             [TeacherEvaluationFollowUpController::class, 'filing'])->name('filing')->whereNumber('period');
        Route::post('/{period}/filing',                            [TeacherEvaluationFollowUpController::class, 'file'])->name('filing.file')->whereNumber('period');
        Route::post('/{period}/filing/scan',                       [TeacherEvaluationFollowUpController::class, 'scan'])->name('filing.scan')->whereNumber('period');
    });

// Teachers: own released results. AUHs: released results of their unit.
Route::middleware(['auth', 'permission:cid.teacher-eval.view-own'])
    ->prefix('my-evaluations')->name('my-evaluations.')
    ->group(function () {
        Route::get('/',                [MyTeacherEvaluationController::class, 'index'])->name('index');
        Route::get('/{period}',        [MyTeacherEvaluationController::class, 'show'])->name('show')->whereNumber('period');
        Route::get('/{period}/pdf',    [MyTeacherEvaluationController::class, 'pdf'])->name('pdf')->whereNumber('period');
        Route::post('/{period}/conference/acknowledge',                  [MyFollowUpController::class, 'acknowledge'])->name('conference.acknowledge')->whereNumber('period');
        Route::post('/{period}/plan/agree',                              [MyFollowUpController::class, 'agree'])->name('plan.agree')->whereNumber('period');
        Route::post('/{period}/plan/return',                             [MyFollowUpController::class, 'returnPlan'])->name('plan.return')->whereNumber('period');
        Route::put('/{period}/plan/actions/{action}/progress',           [MyFollowUpController::class, 'progress'])->name('plan.progress')->whereNumber(['period', 'action']);
    });

Route::middleware(['auth', 'permission:cid.teacher-eval.view-unit'])
    ->prefix('unit-evaluations')->name('unit-evaluations.')
    ->group(function () {
        Route::get('/',                                [UnitTeacherEvaluationController::class, 'index'])->name('index');
        Route::get('/{period}',                        [UnitTeacherEvaluationController::class, 'show'])->name('show')->whereNumber('period');
        Route::get('/{period}/results/{result}/pdf',   [UnitTeacherEvaluationController::class, 'result'])->name('result')->whereNumber(['period', 'result']);
        Route::get('/{period}/consolidated/pdf',       [UnitTeacherEvaluationController::class, 'consolidated'])->name('consolidated')->whereNumber('period');
    });

Route::middleware(['auth', 'permission:cid.teacher-eval.manage'])
    ->prefix('cid/teacher-evaluation-forms')->name('cid.teacher-evaluation-forms.')
    ->group(function () {
        Route::get('/',                          [TeacherEvaluationFormController::class, 'index'])->name('index');
        Route::get('/{form}',                    [TeacherEvaluationFormController::class, 'show'])->name('show')->whereNumber('form');
        Route::post('/{form}/clone',             [TeacherEvaluationFormController::class, 'clone'])->name('clone')->whereNumber('form');
        Route::put('/{form}/sections/{section}', [TeacherEvaluationFormController::class, 'section'])->name('section')->whereNumber(['form', 'section']);
        Route::put('/{form}/items/{item}',       [TeacherEvaluationFormController::class, 'updateItem'])->name('item.update')->whereNumber(['form', 'item']);
        Route::post('/{form}/sections/{section}/items', [TeacherEvaluationFormController::class, 'addItem'])->name('item.add')->whereNumber(['form', 'section']);
        Route::delete('/{form}/items/{item}',    [TeacherEvaluationFormController::class, 'removeItem'])->name('item.remove')->whereNumber(['form', 'item']);
        Route::post('/{form}/publish',           [TeacherEvaluationFormController::class, 'publish'])->name('publish')->whereNumber('form');
    });

Route::middleware(['auth', 'permission:cid.teacher-eval.manage|cid.teacher-eval.view-filing'])
    ->prefix('cid/teacher-evaluations')->name('cid.teacher-evaluations.')
    ->group(function () {
        Route::get('/filed',                  [TeacherEvaluationFollowUpController::class, 'filed'])->name('filed');
        Route::get('/{period}/filing/packet', [TeacherEvaluationFollowUpController::class, 'packet'])->name('filing.packet')->whereNumber('period');
        Route::get('/{period}/filing/scan',   [TeacherEvaluationFollowUpController::class, 'scanDownload'])->name('filing.scan.download')->whereNumber('period');
    });

Route::middleware(['auth', 'permission:cid.teacher-eval.plan'])
    ->prefix('unit-evaluations/{period}/teachers/{teacher}')->name('unit-evaluations.')
    ->whereNumber(['period', 'teacher'])
    ->group(function () {
        Route::get('/followup',                            [UnitFollowUpController::class, 'show'])->name('followup');
        Route::post('/plan/actions',                       [UnitFollowUpController::class, 'storeAction'])->name('plan.actions.store');
        Route::put('/plan/actions/{action}',               [UnitFollowUpController::class, 'updateAction'])->name('plan.actions.update')->whereNumber('action');
        Route::delete('/plan/actions/{action}',            [UnitFollowUpController::class, 'destroyAction'])->name('plan.actions.destroy')->whereNumber('action');
        Route::put('/plan/actions/{action}/progress',      [UnitFollowUpController::class, 'progress'])->name('plan.progress')->whereNumber('action');
        Route::post('/plan/send',                          [UnitFollowUpController::class, 'send'])->name('plan.send');
        Route::post('/plan/confirm',                       [UnitFollowUpController::class, 'confirm'])->name('plan.confirm');
        Route::post('/plan/return',                        [UnitFollowUpController::class, 'returnPlan'])->name('plan.return');
        Route::post('/plan/complete',                      [UnitFollowUpController::class, 'complete'])->name('plan.complete');
    });

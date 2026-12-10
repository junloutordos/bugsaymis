<?php

use App\Http\Controllers\HomeroomAttendance\ActivityAttendanceController;
use App\Http\Controllers\HomeroomAttendance\AdmissionSlipController;
use App\Http\Controllers\HomeroomAttendance\AdmissionSlipRequestController;
use App\Http\Controllers\HomeroomAttendance\AdmissionSlipSignatureController;
use App\Http\Controllers\HomeroomAttendance\ComplianceController;
use App\Http\Controllers\HomeroomAttendance\DailyAttendanceController;
use App\Http\Controllers\HomeroomAttendance\FlagAttendanceController;
use App\Http\Controllers\HomeroomAttendance\LeapAttendanceController;
use App\Http\Controllers\HomeroomAttendance\MonthlyReportController;
use App\Http\Controllers\HomeroomAttendance\MyAdvisoryAdmissionSlipController;
use App\Http\Controllers\HomeroomAttendance\MyAdvisoryController;
use App\Http\Controllers\HomeroomAttendance\MyAdvisoryWhereaboutsController;
use App\Http\Controllers\HomeroomAttendance\SettingsController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Homeroom Attendance Module Routes
|--------------------------------------------------------------------------
|
| Whole-day, homeroom-adviser-level attendance — separate from the
| subject/period-level attendance already tracked inside Class Record.
| Section scope is resolved via AdvisoryScheduleScopeService (Designations
| module), not the legacy Section::adviser column.
|
| Permission scopes:
|   homeroom-attendance.log                 — take daily/activity attendance for own advisory section(s)
|   homeroom-attendance.admission-slip.issue — Registrar: issue Class Admission Slips
|   homeroom-attendance.coordinator-review   — Homeroom Unit Coordinator: approve monthly reports
|   homeroom-attendance.admin                — CID Chief/Administrator: campus-wide oversight
|   homeroom-attendance.settings.manage      — edit deduction-point settings
|
*/

Route::middleware(['auth', 'permission:homeroom-attendance.log'])
    ->prefix('homeroom-attendance')
    ->name('homeroom-attendance.')
    ->group(function () {
        // Daily Attendance — class-record-style quarter grid (page shell +
        // JSON endpoints, same shape as Class Record's attendance tab).
        Route::get('/', [DailyAttendanceController::class, 'index'])->name('index');
        Route::get('/daily/grid', [DailyAttendanceController::class, 'gridData'])->name('daily.grid');
        Route::post('/daily/dates', [DailyAttendanceController::class, 'addDate'])->name('daily.dates.store');
        Route::delete('/daily/dates/{date}', [DailyAttendanceController::class, 'deleteDate'])->name('daily.dates.destroy');
        Route::post('/daily/records', [DailyAttendanceController::class, 'saveRecords'])->name('daily.records.store');
        Route::get('/daily/print', [DailyAttendanceController::class, 'print'])->name('daily.print');

        Route::get('/my-advisory', [MyAdvisoryController::class, 'index'])->name('my-advisory');
        Route::get('/my-advisory/admission-slips', [MyAdvisoryAdmissionSlipController::class, 'index'])->name('my-advisory.admission-slips');
        Route::get('/my-advisory/whereabouts', [MyAdvisoryWhereaboutsController::class, 'index'])->name('my-advisory.whereabouts');

        Route::get('/activities', [ActivityAttendanceController::class, 'index'])->name('activities.index');
        Route::get('/activities/grid', [ActivityAttendanceController::class, 'gridData'])->name('activities.grid');
        Route::get('/activities/print', [ActivityAttendanceController::class, 'print'])->name('activities.print');
        Route::get('/activities/sources', [ActivityAttendanceController::class, 'sources'])->name('activities.sources');
        Route::get('/activities/prefill', [ActivityAttendanceController::class, 'prefill'])->name('activities.prefill');
        Route::get('/activities/create', [ActivityAttendanceController::class, 'create'])->name('activities.create');
        Route::post('/activities', [ActivityAttendanceController::class, 'store'])->name('activities.store');
        Route::get('/activities/{log}/edit', [ActivityAttendanceController::class, 'edit'])->whereNumber('log')->name('activities.edit');
        Route::put('/activities/{log}', [ActivityAttendanceController::class, 'update'])->whereNumber('log')->name('activities.update');
        Route::delete('/activities/{log}', [ActivityAttendanceController::class, 'destroy'])->whereNumber('log')->name('activities.destroy');

        Route::get('/flag', [FlagAttendanceController::class, 'index'])->name('flag.index');
        Route::get('/flag/grid', [FlagAttendanceController::class, 'gridData'])->name('flag.grid');
        Route::post('/flag/dates', [FlagAttendanceController::class, 'addDate'])->name('flag.dates.store');
        Route::delete('/flag/dates/{date}', [FlagAttendanceController::class, 'deleteDate'])->name('flag.dates.destroy');
        Route::post('/flag/records', [FlagAttendanceController::class, 'saveRecords'])->name('flag.records.store');
        Route::get('/flag/print', [FlagAttendanceController::class, 'printQuarter'])->name('flag.print-quarter');
        Route::get('/flag/{date}/print', [FlagAttendanceController::class, 'print'])->name('flag.print');

        Route::get('/monthly-report', [MonthlyReportController::class, 'show'])->name('monthly-report.show');
        Route::post('/monthly-report/generate', [MonthlyReportController::class, 'generate'])->name('monthly-report.generate');
        Route::post('/monthly-report/{report}/submit', [MonthlyReportController::class, 'submit'])->name('monthly-report.submit');
        Route::post('/monthly-report/{report}/cancel', [MonthlyReportController::class, 'cancel'])->name('monthly-report.cancel');
        Route::get('/monthly-report/{report}/print', [MonthlyReportController::class, 'print'])->name('monthly-report.print');
    });

// LeAP Advising attendance — for the section's LeAP adviser (usually not its homeroom adviser), so no
// homeroom permission; the controller checks the Faculty Loading block.
Route::middleware('auth')
    ->prefix('homeroom-attendance')
    ->name('homeroom-attendance.')
    ->group(function () {
        Route::get('/leap', [LeapAttendanceController::class, 'index'])->name('leap.index');
        Route::post('/leap', [LeapAttendanceController::class, 'store'])->name('leap.store');
        Route::delete('/leap/{log}', [LeapAttendanceController::class, 'destroy'])->whereNumber('log')->name('leap.destroy');
    });

Route::middleware(['auth', 'permission:homeroom-attendance.coordinator-review'])
    ->prefix('homeroom-attendance')
    ->name('homeroom-attendance.')
    ->group(function () {
        Route::get('/coordinator', [MonthlyReportController::class, 'coordinatorQueue'])->name('coordinator.index');
        Route::post('/monthly-report/{report}/approve', [MonthlyReportController::class, 'approve'])->name('monthly-report.approve');
        Route::post('/monthly-report/{report}/return', [MonthlyReportController::class, 'returnToDraft'])->name('monthly-report.return');
    });

// Subject-teacher attendance compliance. The per-section matrix and reminders
// serve advisers (own section) and coordinators/admin; the all-sections
// overview is coordinator/admin only. Section scope is enforced in the
// controller via RosterService::authorizedSection().
Route::middleware(['auth', 'permission:homeroom-attendance.log|homeroom-attendance.coordinator-review'])
    ->prefix('homeroom-attendance')
    ->name('homeroom-attendance.')
    ->group(function () {
        Route::get('/compliance/matrix', [ComplianceController::class, 'matrix'])->name('compliance.matrix');
        Route::post('/compliance/remind', [ComplianceController::class, 'remind'])->name('compliance.remind');
    });

// Subject Attendance Monitor — advisers (own section) and coordinators/admin
// (every section in scope); section access is enforced per request.
Route::middleware(['auth', 'permission:homeroom-attendance.log|homeroom-attendance.coordinator-review|homeroom-attendance.admin'])
    ->prefix('homeroom-attendance')
    ->name('homeroom-attendance.')
    ->group(function () {
        Route::get('/monitor', [ComplianceController::class, 'monitor'])->name('monitor');
        Route::get('/monitor/data', [ComplianceController::class, 'data'])->name('monitor.data');
        Route::get('/monitor/report', [ComplianceController::class, 'report'])->name('monitor.report');
        Route::post('/monitor/waive', [ComplianceController::class, 'waive'])->name('monitor.waive');
        Route::delete('/monitor/waive/{waiver}', [ComplianceController::class, 'unwaive'])->name('monitor.unwaive');
    });

Route::middleware(['auth', 'permission:homeroom-attendance.coordinator-review|homeroom-attendance.admin'])
    ->prefix('homeroom-attendance')
    ->name('homeroom-attendance.')
    ->group(function () {
        Route::get('/compliance', [ComplianceController::class, 'index'])->name('compliance.index');
        Route::get('/compliance/overview', [ComplianceController::class, 'overview'])->name('compliance.overview');
    });

Route::middleware(['auth', 'permission:homeroom-attendance.admission-slip.issue'])
    ->prefix('homeroom-attendance')
    ->name('homeroom-attendance.')
    ->group(function () {
        Route::get('/admission-slips', [AdmissionSlipController::class, 'index'])->name('admission-slips.index');
        Route::post('/admission-slips', [AdmissionSlipController::class, 'store'])->name('admission-slips.store');
        Route::patch('/admission-slips/{slip}', [AdmissionSlipController::class, 'update'])->name('admission-slips.update');
        Route::post('/admission-slips/{slip}/void', [AdmissionSlipController::class, 'void'])->name('admission-slips.void');
        Route::post('/admission-slips/close', [AdmissionSlipController::class, 'close'])->name('admission-slips.close');
        Route::post('/admission-slips/close-quarter', [AdmissionSlipController::class, 'closeQuarter'])->name('admission-slips.close-quarter');
        Route::post('/admission-slip-closures/{admissionSlipClosure}/reopen', [AdmissionSlipController::class, 'reopen'])->name('admission-slip-closures.reopen');
        Route::post('/admission-slip-requests/{slipRequest}/approve', [AdmissionSlipRequestController::class, 'approve'])->name('admission-slip-requests.approve');
        Route::post('/admission-slip-requests/{slipRequest}/reject', [AdmissionSlipRequestController::class, 'reject'])->name('admission-slip-requests.reject');
        Route::get('/admission-slip-requests/{slipRequest}/document', [AdmissionSlipRequestController::class, 'document'])->name('admission-slip-requests.document');
    });

// Print/document are viewable either by the issuing permission or
// oversight permission (checked in the controller) OR by a user named in
// the slip's own notified_user_ids (the adviser/subject teacher(s) this
// specific slip concerns) — a per-record check that can't be expressed as
// route middleware, so both routes only require `auth` here and
// AdmissionSlipController::assertCanView() does the real authorization.
Route::middleware(['auth'])
    ->prefix('homeroom-attendance')
    ->name('homeroom-attendance.')
    ->group(function () {
        Route::get('/admission-slips/{slip}/print', [AdmissionSlipController::class, 'print'])->name('admission-slips.print');
        Route::get('/admission-slips/{slip}/document', [AdmissionSlipController::class, 'document'])->name('admission-slips.document');

        // "For Signatures": each person named in a slip's `signers` (office heads, adviser, subject teachers) signs
        // it with their digital signature + PIN. Authorization is per slip, so only `auth` here.
        Route::get('/signatures', [AdmissionSlipSignatureController::class, 'index'])->name('signatures.index');
        Route::post('/signatures/sign', [AdmissionSlipSignatureController::class, 'sign'])->name('signatures.sign');
    });

Route::middleware(['auth', 'permission:homeroom-attendance.settings.manage'])
    ->prefix('homeroom-attendance')
    ->name('homeroom-attendance.')
    ->group(function () {
        Route::get('/settings', [SettingsController::class, 'edit'])->name('settings.edit');
        Route::patch('/settings', [SettingsController::class, 'update'])->name('settings.update');
        Route::patch('/settings/compliance-reminders', [SettingsController::class, 'updateComplianceReminders'])->name('settings.compliance-reminders');
    });

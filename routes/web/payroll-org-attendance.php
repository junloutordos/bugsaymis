<?php

use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

// ══════════════════════════════════════════════════════════════════════════════
// Payroll Module Routes
// ══════════════════════════════════════════════════════════════════════════════
Route::middleware(['auth', 'verified'])->prefix('payroll')->name('payroll.')->group(function () {

    // The old per-run payroll engine was retired; /payroll now lands on the Payroll Workbench.
    Route::get('/', fn () => redirect()->route('payroll.workbench.index'));

    // ── Payroll Workbench (must be before /{payrollRun} wildcard) ──────────────
    Route::prefix('workbench')->name('workbench.')->group(function () {
        $wb = \App\Http\Controllers\Payroll\PayrollWorkbenchController::class;
        Route::middleware('permission:payroll.workbench.view|payroll.certify')->group(function () use ($wb) {
            Route::get('/',                 [$wb, 'index'])->name('index');
            Route::get('/lines/{line}',     [$wb, 'line'])->name('line');
            Route::get('/{period}',         [$wb, 'show'])->name('show');
        });
        $cc = \App\Http\Controllers\Payroll\PayrollCertificationController::class;
        Route::middleware('permission:payroll.workbench.view|payroll.reports.view|payroll.certify')->group(function () use ($cc) {
            Route::get('/{period}/form.pdf',  [$cc, 'formPdf'])->name('form.pdf');
            Route::get('/{period}/form.xlsx', [$cc, 'formXlsx'])->name('form.xlsx');
            Route::get('/{period}/scan',      [$cc, 'scanShow'])->name('scan.show');
        });
        Route::middleware(['permission:payroll.certify', 'mfa.fresh'])->post('/{period}/sign', [$cc, 'sign'])->name('sign');
        Route::middleware('permission:payroll.certify|payroll.workbench.edit')->post('/{period}/reopen', [$cc, 'reopen'])->name('reopen');   // authority is checked in the service
        Route::middleware('permission:payroll.workbench.edit')->group(function () use ($cc) {
            Route::post('/{period}/submit',  [$cc, 'submit'])->name('submit');
            Route::post('/{period}/release', [$cc, 'release'])->name('release');
            Route::post('/{period}/scan',    [$cc, 'scanStore'])->name('scan.store');
        });
        Route::middleware('permission:payroll.workbench.edit')->group(function () use ($wb) {
            Route::post('/',                                          [$wb, 'store'])->name('store');
            Route::post('/{period}/compute',                          [$wb, 'compute'])->name('compute');
            Route::patch('/{period}',                                 [$wb, 'update'])->name('update');
            Route::post('/{period}/employees',                        [$wb, 'addEmployee'])->name('employees.add');
            Route::delete('/lines/{line}',                            [$wb, 'removeEmployee'])->name('employees.remove');
            Route::patch('/lines/{line}/amounts/{component}',         [$wb, 'amount'])->name('amount');
            Route::delete('/lines/{line}/amounts/{amount}/override', [$wb, 'clearOverride'])->name('override.clear');
            Route::patch('/lines/{line}/days',                        [$wb, 'days'])->name('days');
        });
    });
    Route::prefix('variance')->name('variance.')->group(function () {
        $vc = \App\Http\Controllers\Payroll\PayrollVarianceController::class;
        Route::middleware('permission:payroll.reports.view')->group(function () use ($vc) {
            Route::get('/',                      [$vc, 'index'])->name('index');
            Route::get('/runs/{run}',            [$vc, 'show'])->name('show');
            Route::get('/runs/{run}/export.xlsx', [$vc, 'export'])->name('export');
        });
        Route::middleware('permission:payroll.workbench.edit')->post('/{period}/compare', [$vc, 'compare'])->name('compare');
    });
    Route::middleware('permission:payroll.reports.view')->prefix('reports')->name('reports.')->group(function () {
        Route::get('/',                                     [\App\Http\Controllers\Payroll\PayrollReportController::class, 'index'])->name('index');
        Route::get('/{period}/remittance/{agency}.xlsx',    [\App\Http\Controllers\Payroll\PayrollReportController::class, 'remittance'])->name('remittance');
    });
    Route::middleware('permission:payroll.signatories.manage')->prefix('signatories')->name('signatories.')->group(function () {
        $sc = \App\Http\Controllers\Payroll\PayrollSignatoryController::class;
        Route::get('/',        [$sc, 'index'])->name('index');
        Route::get('/lookup',  [$sc, 'lookup'])->name('lookup');
        Route::patch('/{slot}', [$sc, 'update'])->name('update');
    });
    Route::middleware('permission:payroll.salary_basis.manage')->prefix('salary-basis')->name('salary-basis.')->group(function () {
        Route::get('/',  [\App\Http\Controllers\Payroll\SalaryBasisController::class, 'index'])->name('index');
        Route::post('/', [\App\Http\Controllers\Payroll\SalaryBasisController::class, 'store'])->name('store');
    });

    // ── Loans & Deductions (must be before /{payrollRun} wildcard) ─────────────
    Route::middleware('permission:payroll.loans.manage')->prefix('loans')->name('loans.')->group(function () {
        $lc = \App\Http\Controllers\Payroll\PayrollLoanController::class;
        Route::get('/',                  [$lc, 'index'])->name('index');
        Route::get('/lookup',            [$lc, 'lookup'])->name('lookup');
        Route::get('/import',            [$lc, 'importForm'])->name('import.form');
        Route::post('/import',           [$lc, 'import'])->name('import');
        Route::get('/employee/{user}',   [$lc, 'employee'])->name('employee');
        Route::post('/',                 [$lc, 'store'])->name('store');
        Route::patch('/{loan}',          [$lc, 'update'])->name('update');
        Route::post('/{loan}/pause',     [$lc, 'pause'])->name('pause');
        Route::post('/{loan}/resume',    [$lc, 'resume'])->name('resume');
        Route::post('/{loan}/cancel',    [$lc, 'cancel'])->name('cancel');
        Route::post('/{loan}/adjust',    [$lc, 'adjust'])->name('adjust');
    });

    // ── Cashier Payroll Upload (must be before /{payrollRun} wildcard) ─────────
    Route::middleware('permission:payroll.upload|payroll.view_all')->prefix('cashier')->name('cashier.')->group(function () {
        Route::get('/',                                   [\App\Http\Controllers\Payroll\PayrollCashierController::class, 'index'])->name('index');
        Route::get('/upload',                             [\App\Http\Controllers\Payroll\PayrollCashierController::class, 'uploadForm'])->name('upload');
        Route::post('/upload',                            [\App\Http\Controllers\Payroll\PayrollCashierController::class, 'upload'])->name('upload.store');
        Route::get('/csv-template',                       [\App\Http\Controllers\Payroll\PayrollCashierController::class, 'csvTemplate'])->name('csv-template');
        Route::get('/{batch}/preview',                    [\App\Http\Controllers\Payroll\PayrollCashierController::class, 'preview'])->name('preview');
        Route::post('/{batch}/resolve',                   [\App\Http\Controllers\Payroll\PayrollCashierController::class, 'resolve'])->name('resolve');
        Route::post('/{batch}/adjustments',               [\App\Http\Controllers\Payroll\PayrollCashierController::class, 'adjustments'])->name('adjustments');
        Route::post('/{batch}/send',                      [\App\Http\Controllers\Payroll\PayrollCashierController::class, 'send'])->name('send');
        Route::post('/{batch}/send-second-half',          [\App\Http\Controllers\Payroll\PayrollCashierController::class, 'sendSecondHalf'])->name('send-second-half');
        Route::get('/{batch}/status',                     [\App\Http\Controllers\Payroll\PayrollCashierController::class, 'status'])->name('status');
        Route::post('/{batch}/resend',                    [\App\Http\Controllers\Payroll\PayrollCashierController::class, 'resend'])->name('resend');
        Route::get('/{batch}/log.csv',                    [\App\Http\Controllers\Payroll\PayrollCashierController::class, 'auditCsv'])->name('audit-csv');
    });

    // ── Employee Payslip History (must be before /{payrollRun} wildcard) ───────
    Route::prefix('my-payslips')->name('my-payslips.')->group(function () {
        Route::get('/',              [\App\Http\Controllers\Payroll\PayrollEmployeeController::class, 'index'])->name('index');
        Route::get('/{payrollItem}', [\App\Http\Controllers\Payroll\PayrollEmployeeController::class, 'show'])->name('show');
        Route::get('/{payrollItem}/pdf', [\App\Http\Controllers\Payroll\PayrollEmployeeController::class, 'pdf'])->name('pdf');
    });
});

// HR Reports (outside payroll prefix)
Route::middleware(['auth', 'verified'])->prefix('hr')->name('hr.')->group(function () {
    Route::get('/reports/dtr', [\App\Http\Controllers\HR\DtrMonthlySummaryController::class, 'show'])
        ->name('reports.dtr');
});

// ── Organizational Structure Module ───────────────────────────────────────────
Route::middleware(['auth', 'verified'])->prefix('hr/org')->name('hr.org.')->group(function () {

    // ── Chart / tree views (read — any authenticated user with org.view) ────────
    Route::get('/', [\App\Http\Controllers\HR\OrgUnitController::class, 'index'])
        ->name('index');
    Route::get('/tree', [\App\Http\Controllers\HR\OrgUnitController::class, 'tree'])
        ->name('tree');                          // JSON — used by Vue org-chart
    Route::get('/units', [\App\Http\Controllers\HR\OrgUnitController::class, 'list'])
        ->name('units.list');                    // JSON — flat paginated list
    Route::get('/units/{unit}', [\App\Http\Controllers\HR\OrgUnitController::class, 'show'])
        ->name('units.show');                    // Inertia page

    // ── Unit CRUD (require org.units.* permissions) ─────────────────────────────
    Route::post('/units', [\App\Http\Controllers\HR\OrgUnitController::class, 'store'])
        ->name('units.store');
    Route::put('/units/{unit}', [\App\Http\Controllers\HR\OrgUnitController::class, 'update'])
        ->name('units.update');
    Route::patch('/units/{unit}/move', [\App\Http\Controllers\HR\OrgUnitController::class, 'move'])
        ->name('units.move');
    Route::delete('/units/{unit}', [\App\Http\Controllers\HR\OrgUnitController::class, 'destroy'])
        ->name('units.destroy');
    Route::post('/units/{unit}/restore', [\App\Http\Controllers\HR\OrgUnitController::class, 'restore'])
        ->name('units.restore');

    // ── Employee assignments ────────────────────────────────────────────────────
    Route::get('/units/{unit}/assignments', [\App\Http\Controllers\HR\EmployeeUnitAssignmentController::class, 'index'])
        ->name('assignments.index');
    Route::get('/employees/{user}/assignments', [\App\Http\Controllers\HR\EmployeeUnitAssignmentController::class, 'forEmployee'])
        ->name('assignments.for-employee');
    Route::post('/assignments', [\App\Http\Controllers\HR\EmployeeUnitAssignmentController::class, 'store'])
        ->name('assignments.store');
    Route::put('/assignments/{assignment}', [\App\Http\Controllers\HR\EmployeeUnitAssignmentController::class, 'update'])
        ->name('assignments.update');
    Route::patch('/assignments/{assignment}/end', [\App\Http\Controllers\HR\EmployeeUnitAssignmentController::class, 'end'])
        ->name('assignments.end');
    Route::delete('/assignments/{assignment}', [\App\Http\Controllers\HR\EmployeeUnitAssignmentController::class, 'destroy'])
        ->name('assignments.destroy');

    // ── Unit heads ──────────────────────────────────────────────────────────────
    Route::get('/heads', [\App\Http\Controllers\HR\UnitHeadController::class, 'allCurrent'])
        ->name('heads.all');
    Route::get('/units/{unit}/heads', [\App\Http\Controllers\HR\UnitHeadController::class, 'index'])
        ->name('heads.index');
    Route::post('/heads', [\App\Http\Controllers\HR\UnitHeadController::class, 'store'])
        ->name('heads.store');
    Route::put('/heads/{head}', [\App\Http\Controllers\HR\UnitHeadController::class, 'update'])
        ->name('heads.update');
    Route::patch('/heads/{head}/end', [\App\Http\Controllers\HR\UnitHeadController::class, 'end'])
        ->name('heads.end');
    Route::delete('/heads/{head}', [\App\Http\Controllers\HR\UnitHeadController::class, 'destroy'])
        ->name('heads.destroy');

    // ── Sync from legacy divisions/offices ─────────────────────────────────────
    Route::post('/sync-legacy', [\App\Http\Controllers\HR\OrgUnitController::class, 'syncFromLegacy'])
        ->name('sync-legacy');

    // ── Reports ────────────────────────────────────────────────────────────────
    Route::get('/reports', [\App\Http\Controllers\HR\OrgUnitController::class, 'reports'])
        ->name('reports');

    // ── Export & Print ──────────────────────────────────────────────────────────
    Route::get('/print', [\App\Http\Controllers\HR\OrgExportController::class, 'print'])
        ->name('print');
    Route::get('/export/pdf', [\App\Http\Controllers\HR\OrgExportController::class, 'pdf'])
        ->name('export.pdf');
    Route::get('/export/units-csv', [\App\Http\Controllers\HR\OrgExportController::class, 'unitsCsv'])
        ->name('export.units-csv');
    Route::get('/export/assignments-csv', [\App\Http\Controllers\HR\OrgExportController::class, 'assignmentsCsv'])
        ->name('export.assignments-csv');

    // ── Structural versioning ───────────────────────────────────────────────────
    Route::get('/versions', [\App\Http\Controllers\HR\OrganizationalVersionController::class, 'index'])
        ->name('versions.index');
    Route::get('/versions/current', [\App\Http\Controllers\HR\OrganizationalVersionController::class, 'current'])
        ->name('versions.current');
    Route::get('/versions/{version}', [\App\Http\Controllers\HR\OrganizationalVersionController::class, 'show'])
        ->name('versions.show');
    Route::post('/versions', [\App\Http\Controllers\HR\OrganizationalVersionController::class, 'store'])
        ->name('versions.store');
    Route::post('/versions/{version}/approve', [\App\Http\Controllers\HR\OrganizationalVersionController::class, 'approve'])
        ->name('versions.approve');
    Route::post('/versions/{version}/activate', [\App\Http\Controllers\HR\OrganizationalVersionController::class, 'activate'])
        ->name('versions.activate');
    Route::delete('/versions/{version}', [\App\Http\Controllers\HR\OrganizationalVersionController::class, 'destroy'])
        ->name('versions.destroy');
});

// ── Student Attendance Module ──────────────────────────────────────────────────

// Dual-mode kiosk: student self-scan terminals and guard camera iPads are paired separately.
Route::prefix('student-attendance')->name('student-attendance.')->group(function () {
    Route::get('/kiosk', [\App\Http\Controllers\StudentAttendance\KioskController::class, 'index'])
        ->name('kiosk');
    Route::post('/kiosk/unlock', [\App\Http\Controllers\StudentAttendance\KioskAccessController::class, 'unlock'])
        ->middleware(['attendance.device', 'attendance.device-mode:guard_camera'])
        ->name('kiosk.unlock');
    Route::post('/kiosk/lock', [\App\Http\Controllers\StudentAttendance\KioskAccessController::class, 'lock'])
        ->middleware(['attendance.device', 'attendance.device-mode:guard_camera'])
        ->name('kiosk.lock');
    Route::post('/scan', [\App\Http\Controllers\StudentAttendance\ScanController::class, 'scan'])
        ->middleware(['attendance.device', 'attendance.device-mode:guard_camera', 'attendance.scanner', 'throttle:student-attendance-scan'])
        ->name('scan');
    Route::post('/self-scan', [\App\Http\Controllers\StudentAttendance\ScanController::class, 'selfScan'])
        ->middleware(['attendance.device', 'attendance.device-mode:student_self_scan', 'throttle:student-attendance-scan'])
        ->name('self-scan');
    Route::get('/kiosk/status', [\App\Http\Controllers\StudentAttendance\KioskController::class, 'status'])
        ->middleware(['attendance.device', 'attendance.device-mode:guard_camera', 'attendance.scanner'])
        ->name('kiosk.status');
    Route::get('/student/{id}/photo', [\App\Http\Controllers\StudentController::class, 'proxyPhoto'])
        ->whereNumber('id')
        ->middleware(['attendance.device', 'attendance.photo'])
        ->name('student.photo');
    Route::get('/directory/search', [\App\Http\Controllers\StudentAttendance\GuardDirectoryController::class, 'search'])
        ->middleware(['attendance.device', 'attendance.device-mode:guard_camera', 'attendance.scanner', 'throttle:student-attendance-directory'])
        ->name('directory.search');
    Route::get('/directory/students/{student}', [\App\Http\Controllers\StudentAttendance\GuardDirectoryController::class, 'student'])
        ->whereNumber('student')
        ->middleware(['attendance.device', 'attendance.device-mode:guard_camera', 'attendance.scanner', 'throttle:student-attendance-directory'])
        ->name('directory.students.show');
    Route::post('/directory/students/{student}/reveal-contacts', [\App\Http\Controllers\StudentAttendance\GuardDirectoryController::class, 'revealContacts'])
        ->whereNumber('student')
        ->middleware(['attendance.device', 'attendance.device-mode:guard_camera', 'attendance.scanner', 'throttle:student-attendance-contact-reveal'])
        ->name('directory.students.contacts');
    Route::get('/directory/employees/{employee}', [\App\Http\Controllers\StudentAttendance\GuardDirectoryController::class, 'employee'])
        ->whereNumber('employee')
        ->middleware(['attendance.device', 'attendance.device-mode:guard_camera', 'attendance.scanner', 'throttle:student-attendance-directory'])
        ->name('directory.employees.show');
    Route::get('/directory/employees/{employee}/photo', [\App\Http\Controllers\StudentAttendance\GuardDirectoryController::class, 'employeePhoto'])
        ->whereNumber('employee')
        ->middleware(['attendance.device', 'attendance.device-mode:guard_camera', 'attendance.scanner'])
        ->name('employee.photo');
});

// Student link confirmation remains public — accessed via emailed link.
Route::prefix('student-attendance')->name('student-attendance.')->group(function () {
    Route::get('/link/{token}',          [\App\Http\Controllers\StudentAttendance\LinkConfirmController::class, 'show'])->name('link.show');
    Route::post('/link/{token}/confirm', [\App\Http\Controllers\StudentAttendance\LinkConfirmController::class, 'confirm'])->name('link.confirm');
    Route::post('/link/{token}/deny',    [\App\Http\Controllers\StudentAttendance\LinkConfirmController::class, 'deny'])->name('link.deny');
});

// Protected: logs and parent contacts management
Route::middleware(['auth'])->prefix('student-attendance')->name('student-attendance.')->group(function () {

    Route::get('/kiosk/admin-setup', fn () => redirect()->route('student-attendance.kiosk'))
        ->middleware('role:Administrator')
        ->name('kiosk.admin-setup');

    Route::post('/devices/pair', [\App\Http\Controllers\StudentAttendance\DeviceController::class, 'pair'])
        ->middleware('role:Administrator')
        ->name('devices.pair');
    Route::post('/devices/finish-setup', [\App\Http\Controllers\StudentAttendance\KioskAccessController::class, 'finishSetup'])
        ->middleware('role:Administrator')
        ->name('devices.finish-setup');

    Route::get('/devices', [\App\Http\Controllers\StudentAttendance\DeviceController::class, 'index'])
        ->name('devices.index')
        ->middleware('role:Administrator');
    Route::post('/devices/{device}/revoke', [\App\Http\Controllers\StudentAttendance\DeviceController::class, 'revoke'])
        ->name('devices.revoke')
        ->middleware('role:Administrator');
    Route::put('/operators/{user}/pin', [\App\Http\Controllers\StudentAttendance\KioskOperatorController::class, 'setPin'])
        ->name('operators.pin')
        ->middleware('role:Administrator');
    Route::put('/operators/{user}/status', [\App\Http\Controllers\StudentAttendance\KioskOperatorController::class, 'updateStatus'])
        ->name('operators.status')
        ->middleware('role:Administrator');

    Route::get('/logs', [\App\Http\Controllers\StudentAttendance\AttendanceLogController::class, 'index'])
        ->name('logs.index')
        ->middleware('permission:students.attendance.view');

    Route::get('/parents', [\App\Http\Controllers\StudentAttendance\ParentContactController::class, 'index'])
        ->name('parents.index')
        ->middleware('permission:students.attendance.view');
    Route::post('/parents', [\App\Http\Controllers\StudentAttendance\ParentContactController::class, 'store'])
        ->name('parents.store')
        ->middleware('permission:students.attendance.view');
    Route::put('/parents/{parentContact}', [\App\Http\Controllers\StudentAttendance\ParentContactController::class, 'update'])
        ->name('parents.update')
        ->middleware('permission:students.attendance.view');
    Route::delete('/parents/{parentContact}', [\App\Http\Controllers\StudentAttendance\ParentContactController::class, 'destroy'])
        ->name('parents.destroy')
        ->middleware('permission:students.attendance.view');
});

// Development-only: send a test email
if (app()->environment('local')) {
    Route::get('/dev/send-test-email', function () {
        \Illuminate\Support\Facades\Mail::raw('Test email from Atlas (dev route)', function ($m) {
            $m->to('mikelfrancisco@gmail.com')->subject('Atlas dev test');
        });
        return response('OK');
    });
}

/*
|--------------------------------------------------------------------------
| Class Record Routes (Inertia pages + JSON API)
|--------------------------------------------------------------------------
*/
Route::middleware(['auth'])->group(function () {
    Route::get('/class-records',      [\App\Http\Controllers\ClassRecord\ClassRecordPageController::class, 'index'])->name('class-records.page.index');

    // Weekly Assessment Tracker — must be registered BEFORE the {classRecord} wildcard
    Route::get('/class-records/wat',         [\App\Http\Controllers\ClassRecord\WeeklyAssessmentTrackerController::class, 'index'])->name('class-records.wat.index');
    Route::get('/class-records/wat/my-tracker', [\App\Http\Controllers\ClassRecord\WeeklyAssessmentTrackerController::class, 'myTracker'])->name('class-records.wat.my-tracker');
    Route::get('/class-records/wat/print',   [\App\Http\Controllers\ClassRecord\WeeklyAssessmentTrackerController::class, 'printForm'])->name('class-records.wat.print');
    Route::get('/class-records/wat/monitoring', [\App\Http\Controllers\ClassRecord\WatPlottingMonitorController::class, 'index'])->name('class-records.wat.monitoring');
    Route::get('/class-records/wat/monitoring/teacher/{teacher}', [\App\Http\Controllers\ClassRecord\WatPlottingMonitorController::class, 'teacher'])->name('class-records.wat.monitoring.teacher');
    Route::get('/class-records/wat/monitoring/pdf', [\App\Http\Controllers\ClassRecord\WatPlottingMonitorController::class, 'pdf'])->name('class-records.wat.monitoring.pdf');
    Route::get('/class-records/wat/monitoring/xlsx', [\App\Http\Controllers\ClassRecord\WatPlottingMonitorController::class, 'xlsx'])->name('class-records.wat.monitoring.xlsx');
    Route::get('/class-records/wat/review',  [\App\Http\Controllers\ClassRecord\WeeklyAssessmentTrackerController::class, 'review'])->name('class-records.wat.review');
    Route::post('/class-records/wat/review', [\App\Http\Controllers\ClassRecord\WeeklyAssessmentTrackerController::class, 'storeReview'])->name('class-records.wat.review.store');
    Route::post('/class-records/wat/comment', [\App\Http\Controllers\ClassRecord\WeeklyAssessmentTrackerController::class, 'comment'])->name('class-records.wat.comment');
    Route::post('/class-records/wat/coordinator-review', [\App\Http\Controllers\ClassRecord\WeeklyAssessmentTrackerController::class, 'coordinatorReview'])->name('class-records.wat.coordinator-review');
    Route::post('/class-records/wat/coordinator-review-all', [\App\Http\Controllers\ClassRecord\WeeklyAssessmentTrackerController::class, 'coordinatorReviewAll'])->name('class-records.wat.coordinator-review-all');
    Route::post('/class-records/wat/generate-revision', [\App\Http\Controllers\ClassRecord\WeeklyAssessmentTrackerController::class, 'generateRevision'])->name('class-records.wat.generate-revision');

    // Reschedule requests (teacher files → Homeroom Coordinator accepts / declines)
    Route::get('/class-records/wat/reschedules/preview', [\App\Http\Controllers\ClassRecord\WatRescheduleController::class, 'preview'])->name('class-records.wat.reschedules.preview');
    Route::post('/class-records/wat/reschedules', [\App\Http\Controllers\ClassRecord\WatRescheduleController::class, 'store'])->name('class-records.wat.reschedules.store');
    Route::post('/class-records/wat/reschedules/{reschedule}/accept', [\App\Http\Controllers\ClassRecord\WatRescheduleController::class, 'accept'])->name('class-records.wat.reschedules.accept');
    Route::post('/class-records/wat/reschedules/{reschedule}/reject', [\App\Http\Controllers\ClassRecord\WatRescheduleController::class, 'reject'])->name('class-records.wat.reschedules.reject');
    Route::post('/class-records/wat/reschedules/{reschedule}/cancel', [\App\Http\Controllers\ClassRecord\WatRescheduleController::class, 'cancel'])->name('class-records.wat.reschedules.cancel');

    // Summary of ILA Compliance (ACIDAA → CID Chief → Campus Director) — before the {classRecord} wildcard
    Route::get('/class-records/ila-summary',      [\App\Http\Controllers\ClassRecord\IlaComplianceSummaryController::class, 'index'])->name('class-records.ila-summary.index');
    Route::get('/class-records/ila-summary/pdf',  [\App\Http\Controllers\ClassRecord\IlaComplianceSummaryController::class, 'pdf'])->name('class-records.ila-summary.pdf');
    Route::post('/class-records/ila-summary/submit', [\App\Http\Controllers\ClassRecord\IlaComplianceSummaryController::class, 'submit'])->name('class-records.ila-summary.submit');

    // CID Chief / Academic Unit Head read-only monitoring dashboard — must be
    // registered BEFORE the {classRecord} wildcard
    Route::get('/class-records/monitoring', [\App\Http\Controllers\ClassRecord\ClassRecordMonitorController::class, 'index'])->name('class-records.monitor.index');

    Route::get('/class-records/{classRecord}', [\App\Http\Controllers\ClassRecord\ClassRecordPageController::class, 'show'])->name('class-records.page.show');
});

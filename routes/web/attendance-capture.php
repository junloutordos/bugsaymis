<?php

use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

// ─── Work From Home (WFH) Module ─────────────────────────────────────────────
Route::middleware(['auth', 'permission:wfh.view'])->prefix('hr/wfh')->name('hr.wfh.')->group(function () {

    // Inertia dashboard page
    Route::get('/', [\App\Http\Controllers\HumanResource\WFHAttendanceController::class, 'index'])
        ->name('index');

    // Time In / Time Out (JSON API, called via axios)
    Route::post('/time-in',  [\App\Http\Controllers\HumanResource\WFHAttendanceController::class, 'timeIn'])
        ->middleware('permission:wfh.time-in')
        ->name('time-in');
    Route::post('/time-out', [\App\Http\Controllers\HumanResource\WFHAttendanceController::class, 'timeOut'])
        ->middleware('permission:wfh.time-out')
        ->name('time-out');
    Route::post('/break-out', [\App\Http\Controllers\HumanResource\WFHAttendanceController::class, 'breakOut'])
        ->middleware('permission:wfh.time-in')
        ->name('break-out');
    Route::post('/break-in', [\App\Http\Controllers\HumanResource\WFHAttendanceController::class, 'breakIn'])
        ->middleware('permission:wfh.time-in')
        ->name('break-in');

    // Attendance records
    Route::get('/attendance',     [\App\Http\Controllers\HumanResource\WFHAttendanceController::class, 'myAttendance'])
        ->name('attendance.index');
    Route::get('/attendance/{wfhAttendance}', [\App\Http\Controllers\HumanResource\WFHAttendanceController::class, 'show'])
        ->name('attendance.show');

    // Accomplishments
    Route::get('/accomplishments',                    [\App\Http\Controllers\HumanResource\WFHAccomplishmentController::class, 'index'])
        ->name('accomplishments.index');
    Route::post('/accomplishments',                   [\App\Http\Controllers\HumanResource\WFHAccomplishmentController::class, 'store'])
        ->middleware('permission:wfh.accomplishments.create')
        ->name('accomplishments.store');
    Route::put('/accomplishments/{wfhAccomplishment}',    [\App\Http\Controllers\HumanResource\WFHAccomplishmentController::class, 'update'])
        ->middleware('permission:wfh.accomplishments.create')
        ->name('accomplishments.update');
    Route::delete('/accomplishments/{wfhAccomplishment}', [\App\Http\Controllers\HumanResource\WFHAccomplishmentController::class, 'destroy'])
        ->middleware('permission:wfh.accomplishments.delete')
        ->name('accomplishments.destroy');

    // Monitoring — users with wfh.monitor permission only
    Route::get('/monitor',      [\App\Http\Controllers\HumanResource\WFHAttendanceController::class, 'monitorPage'])
        ->middleware('permission:wfh.monitor')
        ->name('monitor.page');
    Route::get('/monitor/data', [\App\Http\Controllers\HumanResource\WFHAttendanceController::class, 'monitor'])
        ->middleware('permission:wfh.monitor')
        ->name('monitor');

    // Print views
    Route::get('/print/timelogs',       [\App\Http\Controllers\HumanResource\WFHAttendanceController::class, 'printTimeLogs'])
        ->name('print.timelogs');
    Route::get('/print/accomplishments', [\App\Http\Controllers\HumanResource\WFHAttendanceController::class, 'printAccomplishments'])
        ->name('print.accomplishments');

    // Image proxy — streams Drive photos server-side (no client Google auth needed)
    Route::get('/photo/{fileId}', [\App\Http\Controllers\HumanResource\WFHAttendanceController::class, 'photo'])
        ->name('photo')
        ->where('fileId', '[a-zA-Z0-9_.=-]+');  // dot needed for s3.<base64url> format
});
// ─────────────────────────────────────────────────────────────────────────────

// ─── Online Time Punches (Facial Recognition) Module ─────────────────────────
Route::middleware(['auth', 'permission:hr.online-punch.record'])->prefix('hr/online-punch')->name('hr.online-punch.')->group(function () {
    Route::get('/', [\App\Http\Controllers\HR\OnlineTimePunchController::class, 'index'])
        ->name('index');

    Route::post('/challenge/start', [\App\Http\Controllers\HR\OnlineTimePunchController::class, 'challengeStart'])
        ->name('challenge.start');

    Route::post('/location-check', [\App\Http\Controllers\HR\OnlineTimePunchController::class, 'locationCheck'])
        ->name('location-check');

    Route::post('/punch', [\App\Http\Controllers\HR\OnlineTimePunchController::class, 'punch'])
        ->name('punch');

    Route::get('/my-punches', [\App\Http\Controllers\HR\OnlineTimePunchController::class, 'myPunches'])
        ->name('my-punches');

    // Monitoring — users with hr.online-punch.monitor permission only
    Route::get('/monitor', [\App\Http\Controllers\HR\OnlineTimePunchController::class, 'monitorPage'])
        ->middleware('permission:hr.online-punch.monitor')
        ->name('monitor.page');
    Route::get('/monitor/data', [\App\Http\Controllers\HR\OnlineTimePunchController::class, 'monitor'])
        ->middleware('permission:hr.online-punch.monitor')
        ->name('monitor');

    // Geofence zones — users with hr.online-punch.manage-geofence permission only
    Route::get('/geofence-zones', [\App\Http\Controllers\HR\OnlineTimePunchController::class, 'geofenceZones'])
        ->middleware('permission:hr.online-punch.manage-geofence')
        ->name('geofence-zones.index');
    Route::post('/geofence-zones', [\App\Http\Controllers\HR\OnlineTimePunchController::class, 'storeGeofenceZone'])
        ->middleware('permission:hr.online-punch.manage-geofence')
        ->name('geofence-zones.store');
    Route::put('/geofence-zones/{zone}', [\App\Http\Controllers\HR\OnlineTimePunchController::class, 'updateGeofenceZone'])
        ->middleware('permission:hr.online-punch.manage-geofence')
        ->name('geofence-zones.update');
    Route::delete('/geofence-zones/{zone}', [\App\Http\Controllers\HR\OnlineTimePunchController::class, 'destroyGeofenceZone'])
        ->middleware('permission:hr.online-punch.manage-geofence')
        ->name('geofence-zones.destroy');

    // Trusted networks — users with hr.online-punch.manage-geofence permission only
    Route::get('/network-rules', [\App\Http\Controllers\HR\OnlineTimePunchController::class, 'networkRules'])
        ->middleware('permission:hr.online-punch.manage-geofence')
        ->name('network-rules.index');
    Route::post('/network-rules', [\App\Http\Controllers\HR\OnlineTimePunchController::class, 'storeNetworkRule'])
        ->middleware('permission:hr.online-punch.manage-geofence')
        ->name('network-rules.store');
    Route::put('/network-rules/{rule}', [\App\Http\Controllers\HR\OnlineTimePunchController::class, 'updateNetworkRule'])
        ->middleware('permission:hr.online-punch.manage-geofence')
        ->name('network-rules.update');
    Route::delete('/network-rules/{rule}', [\App\Http\Controllers\HR\OnlineTimePunchController::class, 'destroyNetworkRule'])
        ->middleware('permission:hr.online-punch.manage-geofence')
        ->name('network-rules.destroy');

    // Image proxy
    Route::get('/photo/{fileId}', [\App\Http\Controllers\HR\OnlineTimePunchController::class, 'photo'])
        ->name('photo')
        ->where('fileId', '[a-zA-Z0-9_.=-]+');
});

// ─── Face Enrollment Module ───────────────────────────────────────────────────
Route::middleware(['auth'])->prefix('hr/face-enrollment')->name('hr.face-enrollment.')->group(function () {
    // Employee self-enrollment
    Route::get('/self', [\App\Http\Controllers\HR\FaceEnrollmentController::class, 'selfEnrollPage'])
        ->middleware('permission:hr.face-enrollment.self')
        ->name('self');
    Route::post('/self', [\App\Http\Controllers\HR\FaceEnrollmentController::class, 'store'])
        ->middleware('permission:hr.face-enrollment.self')
        ->name('store');
    Route::get('/my-status', [\App\Http\Controllers\HR\FaceEnrollmentController::class, 'myStatus'])
        ->middleware('permission:hr.face-enrollment.self')
        ->name('my-status');

    // HR review queue
    Route::get('/', [\App\Http\Controllers\HR\FaceEnrollmentController::class, 'index'])
        ->middleware('permission:hr.face-enrollment.manage')
        ->name('index');
    Route::get('/data', [\App\Http\Controllers\HR\FaceEnrollmentController::class, 'data'])
        ->middleware('permission:hr.face-enrollment.manage')
        ->name('data');
    Route::post('/{enrollment}/approve', [\App\Http\Controllers\HR\FaceEnrollmentController::class, 'approve'])
        ->middleware('permission:hr.face-enrollment.manage')
        ->name('approve');
    Route::post('/{enrollment}/reject', [\App\Http\Controllers\HR\FaceEnrollmentController::class, 'reject'])
        ->middleware('permission:hr.face-enrollment.manage')
        ->name('reject');

    // Image proxy
    Route::get('/photo/{fileId}', [\App\Http\Controllers\HR\FaceEnrollmentController::class, 'photo'])
        ->name('photo')
        ->where('fileId', '[a-zA-Z0-9_.=-]+');
});
// ─────────────────────────────────────────────────────────────────────────────

// Library statistics printable report
Route::middleware('auth')->get('/library/statistics/report', [\App\Http\Controllers\LibraryAttendanceController::class, 'report'])->name('library.statistics.report');
    // Students CRUD (Registrar / public admin may use)
    Route::get('/students', [\App\Http\Controllers\StudentController::class, 'index'])->middleware('role:Administrator|Registrar')
        ->name('students.index');
    Route::get('/students/export', [\App\Http\Controllers\StudentController::class, 'export'])->middleware(['role:Administrator|Registrar', 'mfa.fresh'])
        ->name('students.export');
    Route::get('/students/export/count', [\App\Http\Controllers\StudentController::class, 'exportCount'])->middleware('role:Administrator|Registrar')
        ->name('students.export.count');
    Route::get('/students/{id}', [\App\Http\Controllers\StudentController::class, 'show'])->whereNumber('id')->middleware('role:Administrator|Registrar')->name('students.show');
    Route::get('/students/{id}/id-card', [\App\Http\Controllers\StudentController::class, 'idCard'])->middleware('role:Administrator|Registrar')->name('students.id-card');
    Route::get('/students/create', [\App\Http\Controllers\StudentController::class, 'create'])->name('students.create');
    Route::post('/students', [\App\Http\Controllers\StudentController::class, 'store'])->name('students.store');
    Route::get('/students/{id}/edit', [\App\Http\Controllers\StudentController::class, 'edit'])->middleware('role:Administrator|Registrar')
        ->name('students.edit');
    Route::put('/students/{id}', [\App\Http\Controllers\StudentController::class, 'update'])->name('students.update');
    Route::delete('/students/{id}', [\App\Http\Controllers\StudentController::class, 'destroy'])->name('students.destroy');
    Route::get('/students/{id}/photo', [\App\Http\Controllers\StudentController::class, 'proxyPhoto'])->name('students.photo');
    Route::post('/students/{id}/photo', [\App\Http\Controllers\StudentController::class, 'updatePhoto'])->name('students.photo.update');
    Route::post('/students/{id}/withdraw', [\App\Http\Controllers\StudentController::class, 'withdraw'])->name('students.withdraw');
    Route::get('/students/change-requests', [\App\Http\Controllers\StudentProfileChangeRequestController::class, 'index'])->name('students.change-requests.index');
    Route::post('/students/change-requests/{changeRequest}/approve', [\App\Http\Controllers\StudentProfileChangeRequestController::class, 'approve'])->name('students.change-requests.approve');
    Route::post('/students/change-requests/{changeRequest}/reject', [\App\Http\Controllers\StudentProfileChangeRequestController::class, 'reject'])->name('students.change-requests.reject');
    // Library attendance (authenticated view)
    Route::get('/library/attendance', [\App\Http\Controllers\LibraryAttendanceController::class, 'index'])
        ->name('library.attendance.index')
        ->middleware('permission:library.manage');

    // Library collections (CRUD for librarians/admins)
    Route::get('/library/collections', [\App\Http\Controllers\LibraryCollectionsController::class, 'index'])
        ->name('library.collections.index')
        ->middleware('permission:library.manage');
    Route::post('/library/collections', [\App\Http\Controllers\LibraryCollectionsController::class, 'store'])
        ->name('library.collections.store')
        ->middleware('permission:library.manage');
    // Library dashboard, reports and records management
    Route::get('/library/dashboard', [\App\Http\Controllers\LibraryDashboardController::class, 'index'])
        ->name('library.dashboard')
        ->middleware('permission:library.view|library.manage');
    Route::get('/library/reports', [\App\Http\Controllers\LibraryReportsController::class, 'index'])
        ->name('library.reports.index')
        ->middleware('permission:library.manage');
    Route::get('/library/reports/export', [\App\Http\Controllers\LibraryReportsController::class, 'export'])
        ->name('library.reports.export')
        ->middleware('permission:library.manage');
    Route::get('/library/records', [\App\Http\Controllers\LibraryRecordsController::class, 'index'])
        ->name('library.records.index')
        ->middleware('permission:library.manage');
    Route::get('/library/records/export', [\App\Http\Controllers\LibraryRecordsController::class, 'export'])
        ->name('library.records.export')
        ->middleware('permission:library.manage');
    Route::post('/library/records/archive', [\App\Http\Controllers\LibraryRecordsController::class, 'archive'])
        ->name('library.records.archive')
        ->middleware('permission:library.manage');
    Route::post('/library/records/restore', [\App\Http\Controllers\LibraryRecordsController::class, 'restore'])
        ->name('library.records.restore')
        ->middleware('permission:library.manage');
    Route::post('/library/collections/import-status', [\App\Http\Controllers\LibraryCollectionsController::class, 'importStatus'])
        ->name('library.collections.import-status')
        ->middleware('permission:library.manage');
    Route::put('/library/collections/{id}', [\App\Http\Controllers\LibraryCollectionsController::class, 'update'])
        ->name('library.collections.update')
        ->middleware('permission:library.manage');
    Route::delete('/library/collections/{id}', [\App\Http\Controllers\LibraryCollectionsController::class, 'destroy'])
        ->name('library.collections.destroy')
        ->middleware('permission:library.manage');

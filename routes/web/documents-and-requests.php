<?php

use App\Http\Controllers\ITJobRequestController;
use App\Http\Controllers\ICTEquipmentController;
use App\Http\Controllers\ComputerLabController;
use App\Http\Controllers\ComputerLabScheduleApprovalController;
use App\Http\Controllers\VehicleRequestController;
use App\Http\Controllers\ICTPMSHistoryController;
use App\Http\Controllers\EmployeeFunctionController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\RolesController;
use App\Http\Controllers\PMSController;
use App\Http\Controllers\PmsAttendanceController;
use App\Http\Controllers\AgencyOutcomeController;
use App\Http\Controllers\DostChainController;
use App\Http\Controllers\DostPillarController;
use App\Http\Controllers\DostStrategyController;
use App\Http\Controllers\DostSubStrategyController;
use App\Http\Controllers\DostStrategicPlanController;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\VehicleController;
use App\Http\Controllers\FacilityController;

    // ── Document Tracking System ──────────────────────────────────────────────
    Route::prefix('document-tracking')->name('document-tracking.')->group(function () {
        // Static/prefix routes MUST come before the /{document} wildcard
        Route::get('/',    [\App\Http\Controllers\DocumentTrackingController::class, 'index'])->name('index');
        Route::post('/',   [\App\Http\Controllers\DocumentTrackingController::class, 'store'])->name('store');
        Route::get('/chain-preview', [\App\Http\Controllers\DocumentTrackingController::class, 'chainPreview'])->name('chain-preview');

        // Routing step actions (static path segment "routings" — before wildcard)
        Route::post('/routings/{routing}/receive', [\App\Http\Controllers\DocumentTrackingController::class, 'receive'])->name('receive');
        Route::post('/routings/{routing}/decide',  [\App\Http\Controllers\DocumentTrackingController::class, 'decide'])->name('decide');
        Route::post('/routings/{routing}/act',     [\App\Http\Controllers\DocumentTrackingController::class, 'act'])->name('act');
        Route::post('/routings/{routing}/forward', [\App\Http\Controllers\DocumentTrackingController::class, 'forward'])->name('forward');
        Route::post('/routings/{routing}/return',  [\App\Http\Controllers\DocumentTrackingController::class, 'returnDoc'])->name('return');
        Route::post('/routings/{routing}/review',  [\App\Http\Controllers\DocumentTrackingController::class, 'review'])->name('review');
        Route::post('/routings/{routing}/resend-email', [\App\Http\Controllers\DocumentTrackingController::class, 'resendRoutingEmail'])->name('resend-email');

        // Document Type management ("types" prefix — before wildcard)
        // Types and their routing steps decide who approves documents — document admins only (the UI already hides them from everyone else).
        Route::prefix('types')->name('types.')->middleware('permission:documents.approve')->group(function () {
            Route::get('/',    [\App\Http\Controllers\DocumentTypeController::class, 'index'])->name('index');
            Route::post('/',   [\App\Http\Controllers\DocumentTypeController::class, 'store'])->name('store');
            Route::put('/{documentType}',   [\App\Http\Controllers\DocumentTypeController::class, 'update'])->name('update');
            Route::delete('/{documentType}',[\App\Http\Controllers\DocumentTypeController::class, 'destroy'])->name('destroy');
            Route::post('/{documentType}/steps',  [\App\Http\Controllers\DocumentTypeController::class, 'storeStep'])->name('steps.store');
            Route::post('/{documentType}/reorder',[\App\Http\Controllers\DocumentTypeController::class, 'reorderSteps'])->name('steps.reorder');
            Route::put('/steps/{step}',    [\App\Http\Controllers\DocumentTypeController::class, 'updateStep'])->name('steps.update');
            Route::delete('/steps/{step}', [\App\Http\Controllers\DocumentTypeController::class, 'destroyStep'])->name('steps.destroy');
        });

        // Wildcard /{document} LAST — after all static segments
        Route::get('/{document}',                   [\App\Http\Controllers\DocumentTrackingController::class, 'show'])->name('show');
        Route::put('/{document}',                   [\App\Http\Controllers\DocumentTrackingController::class, 'update'])->name('update');
        Route::post('/{document}/complete',          [\App\Http\Controllers\DocumentTrackingController::class, 'complete'])->name('complete');
        Route::post('/{document}/withdraw',          [\App\Http\Controllers\DocumentTrackingController::class, 'withdraw'])->name('withdraw');
        Route::post('/{document}/resubmit',          [\App\Http\Controllers\DocumentTrackingController::class, 'resubmit'])->name('resubmit');
        Route::post('/{document}/annotate',          [\App\Http\Controllers\DocumentTrackingController::class, 'annotate'])->name('annotate');
        Route::get('/{document}/scan/{attachment}',  [\App\Http\Controllers\DocumentTrackingController::class, 'viewScan'])->name('scan');
        Route::get('/{document}/routing-slip',       [\App\Http\Controllers\DocumentTrackingController::class, 'routingSlipPdf'])->name('routing-slip.pdf');
        Route::post('/{document}/routing-slip',      [\App\Http\Controllers\DocumentTrackingController::class, 'recordSlip'])->name('routing-slip.store');
        Route::post('/{document}/routing-slip/annotations', [\App\Http\Controllers\DocumentTrackingController::class, 'encodeSlip'])->name('routing-slip.annotations');
        Route::post('/{document}/resend-unsent-emails', [\App\Http\Controllers\DocumentTrackingController::class, 'resendUnsentEmails'])->name('resend-unsent-emails');
        Route::post('/{document}/office-dispatches/{dispatch}/resend', [\App\Http\Controllers\DocumentTrackingController::class, 'resendOfficeDispatch'])->name('office-dispatch.resend')->whereNumber('dispatch');
    });

    // ── Outgoing correspondences to parents/guardians (SWR-2026-0030) ─────────────────
    Route::prefix('/correspondences')->name('correspondences.')->group(function () {
        $C = \App\Http\Controllers\CorrespondenceController::class;
        Route::get('/',        [$C, 'index'])->middleware('permission:rmu.correspondences.create|rmu.correspondences.view|rmu.correspondences.send')->name('index');
        Route::get('/create',  [$C, 'create'])->middleware('permission:rmu.correspondences.create')->name('create');
        Route::post('/',       [$C, 'store'])->middleware('permission:rmu.correspondences.create')->name('store');
        Route::get('/students/search', [$C, 'searchStudents'])->middleware('permission:rmu.correspondences.create')->name('students.search');
        Route::get('/{correspondence}',        [$C, 'show'])->whereNumber('correspondence')->middleware('permission:rmu.correspondences.create|rmu.correspondences.view|rmu.correspondences.send')->name('show');
        Route::get('/{correspondence}/file',   [$C, 'file'])->whereNumber('correspondence')->middleware('permission:rmu.correspondences.create|rmu.correspondences.view|rmu.correspondences.send')->name('file');
        Route::get('/{correspondence}/edit',   [$C, 'edit'])->whereNumber('correspondence')->middleware('permission:rmu.correspondences.create')->name('edit');
        Route::put('/{correspondence}',        [$C, 'update'])->whereNumber('correspondence')->middleware('permission:rmu.correspondences.create')->name('update');
        Route::post('/{correspondence}/withdraw', [$C, 'withdraw'])->whereNumber('correspondence')->middleware('permission:rmu.correspondences.create')->name('withdraw');
        Route::middleware('permission:rmu.correspondences.send')->group(function () use ($C) {
            Route::post('/{correspondence}/return',  [$C, 'returnToRequester'])->whereNumber('correspondence')->name('return');
            Route::post('/{correspondence}/release', [$C, 'release'])->whereNumber('correspondence')->name('release');
            Route::post('/{correspondence}/recipients/{recipient}/resend', [$C, 'resend'])->whereNumber(['correspondence', 'recipient'])->name('recipients.resend');
            Route::post('/{correspondence}/recipients/{recipient}/revoke', [$C, 'revoke'])->whereNumber(['correspondence', 'recipient'])->name('recipients.revoke');
        });
    });

    // Messengerial CRUD routes (any authenticated user may create; controller enforces edit/delete rules)
    Route::get('/messengerial', [\App\Http\Controllers\MessengerialController::class, 'index'])->name('messengerial.index');
    Route::post('/messengerial', [\App\Http\Controllers\MessengerialController::class, 'store'])->name('messengerial.store');
    Route::put('/messengerial/{messengerialRequest}', [\App\Http\Controllers\MessengerialController::class, 'update'])->name('messengerial.update');
    Route::delete('/messengerial/{messengerialRequest}', [\App\Http\Controllers\MessengerialController::class, 'destroy'])->name('messengerial.destroy');

    // Messengerial — Division Chief in-app approval
    Route::middleware(['auth', 'permission:messengerial.dc-approve|messengerial.ocd-approve'])->group(function () {
        Route::get('/messengerial/for-approval', [\App\Http\Controllers\MessengerialController::class, 'forApproval'])
            ->name('messengerial.for-approval');
        Route::post('/messengerial/{messengerialRequest}/division-chief-action', [\App\Http\Controllers\MessengerialController::class, 'divisionChiefAction'])
            ->name('messengerial.division-chief-action');
    });

    // Health Services - Consultations page
    Route::get('/consultations', [\App\Http\Controllers\ConsultationController::class, 'index'])->name('consultations.index');
    Route::post('/consultations', [\App\Http\Controllers\ConsultationController::class, 'store'])->name('consultations.store');
    Route::put('/consultations/{consultation}', [\App\Http\Controllers\ConsultationController::class, 'update'])->name('consultations.update');
    Route::get('/consultations/{consultation}/print', [\App\Http\Controllers\ConsultationController::class, 'print'])->name('consultations.print');
    Route::delete('/consultations/{consultation}', [\App\Http\Controllers\ConsultationController::class, 'destroy'])->name('consultations.destroy');

    // Health statistics report (date range -> bar chart by reason split by sex)
    Route::get('/health/statistics', [\App\Http\Controllers\HealthStatisticsController::class, 'report'])->name('health.statistics.report');

    // Physician Schedule CRUD (Health > Schedule)
    Route::get('/physician-schedule', [\App\Http\Controllers\PhysicianScheduleController::class, 'index'])->middleware('permission:health.manage')
        ->name('physician-schedule.index');
    Route::post('/physician-schedule', [\App\Http\Controllers\PhysicianScheduleController::class, 'store'])->middleware('permission:health.manage')
        ->name('physician-schedule.store');
    Route::put('/physician-schedule/{schedule}', [\App\Http\Controllers\PhysicianScheduleController::class, 'update'])->middleware('permission:health.manage')
        ->name('physician-schedule.update');
    Route::delete('/physician-schedule/{schedule}', [\App\Http\Controllers\PhysicianScheduleController::class, 'destroy'])->middleware('permission:health.manage')
        ->name('physician-schedule.destroy');

    // Print facility request
    Route::get('/facility-requests/{facilityRequest}/print', [\App\Http\Controllers\FacilityRequestController::class, 'printTicket'])
        ->name('facility-requests.print')
        ->middleware('permission:facilities.manage');

    Route::post('/vehicle-requests/{vehicleRequest}/decline/{chief}', [VehicleRequestController::class, 'submitDecline'])
        ->name('vehicle-requests.decline.submit')
        ->middleware(['signed']);
    Route::middleware('permission:vehicles.manage')->group(function () {
        Route::put('/vehicle-requests/{vehicleRequest}', [VehicleRequestController::class, 'update'])->name('vehicle-requests.update');
        Route::delete('/vehicle-requests/{vehicleRequest}', [VehicleRequestController::class, 'destroy'])->name('vehicle-requests.destroy');
    });
    Route::middleware('permission:facilities.manage')->group(function () {
        Route::put('/facility-requests/{facilityRequest}', [\App\Http\Controllers\FacilityRequestController::class, 'update'])->name('facility-requests.update');
        Route::delete('/facility-requests/{facilityRequest}', [\App\Http\Controllers\FacilityRequestController::class, 'destroy'])->name('facility-requests.destroy');
    });

    // Only MIS/Admin can assess requests
    Route::post('/job-requests/{jobRequest}/assess', [ITJobRequestController::class, 'assess'])
        ->middleware('permission:it.requests.manage')
        ->name('jobrequests.assess');

    Route::put('/job-requests/{itJobRequest}/update', [ITJobRequestController::class, 'update'])
    ->name('job-requests.update');

    Route::get('/ict-equipments', [ICTEquipmentController::class, 'index'])->middleware('permission:it.equipment.view|it.equipment.manage')
        ->name('ict-equipments.index');
    Route::get('/atlas-sentinel/health-dashboard', [ICTEquipmentController::class, 'healthDashboard'])
        ->middleware('permission:it.equipment.view')
        ->name('atlas-sentinel.health-dashboard');
    Route::get('/atlas-sentinel/health-dashboard/{device}/history', [ICTEquipmentController::class, 'healthHistory'])
        ->middleware('permission:it.equipment.view')
        ->name('atlas-sentinel.health-dashboard.history');
    Route::get('/atlas-sentinel/health-dashboard/{device}/specs', [ICTEquipmentController::class, 'healthSpecs'])
        ->middleware('permission:it.equipment.view')
        ->name('atlas-sentinel.health-dashboard.specs');

    // Atlas Sentinel remote-help queue (attended RustDesk sessions)
    Route::middleware('permission:atlas.sentinel.remote-help.manage')->group(function () {
        Route::get('/atlas-sentinel/remote-help', [\App\Http\Controllers\AtlasSentinelRemoteHelpController::class, 'index'])
            ->name('atlas-sentinel.remote-help.index');
        Route::get('/atlas-sentinel/remote-help/poll', [\App\Http\Controllers\AtlasSentinelRemoteHelpController::class, 'poll'])
            ->name('atlas-sentinel.remote-help.poll');
        Route::post('/atlas-sentinel/remote-help/{helpRequest}/claim', [\App\Http\Controllers\AtlasSentinelRemoteHelpController::class, 'claim'])
            ->name('atlas-sentinel.remote-help.claim');
        Route::post('/atlas-sentinel/remote-help/{helpRequest}/reveal', [\App\Http\Controllers\AtlasSentinelRemoteHelpController::class, 'reveal'])
            ->name('atlas-sentinel.remote-help.reveal');
        Route::post('/atlas-sentinel/remote-help/{helpRequest}/end', [\App\Http\Controllers\AtlasSentinelRemoteHelpController::class, 'end'])
            ->name('atlas-sentinel.remote-help.end');
    });

    // Atlas Sentinel document backups — schedule management + status
    Route::get('/atlas-sentinel/backups', [\App\Http\Controllers\AtlasSentinelBackupController::class, 'index'])
        ->middleware('permission:it.equipment.view')
        ->name('atlas-sentinel.backups.index');
    Route::post('/atlas-sentinel/backups', [\App\Http\Controllers\AtlasSentinelBackupController::class, 'store'])
        ->middleware('permission:it.equipment.manage')
        ->name('atlas-sentinel.backups.store');
    Route::put('/atlas-sentinel/backups/{schedule}', [\App\Http\Controllers\AtlasSentinelBackupController::class, 'update'])
        ->middleware('permission:it.equipment.manage')
        ->name('atlas-sentinel.backups.update');
    Route::delete('/atlas-sentinel/backups/{schedule}', [\App\Http\Controllers\AtlasSentinelBackupController::class, 'destroy'])
        ->middleware('permission:it.equipment.manage')
        ->name('atlas-sentinel.backups.destroy');
    Route::post('/atlas-sentinel/backups/{schedule}/run-now', [\App\Http\Controllers\AtlasSentinelBackupController::class, 'runNow'])
        ->middleware('permission:it.equipment.manage')
        ->name('atlas-sentinel.backups.run-now');
    Route::post('/ict-equipments', [ICTEquipmentController::class, 'store'])->middleware('permission:it.equipment.manage')
        ->name('ict-equipments.store');
    Route::put('/ict-equipments/{ictEquipment}', [ICTEquipmentController::class, 'update'])
    ->middleware('permission:it.equipment.manage')
        ->name('ict-equipments.update');

    // Delete ICT Equipment
    Route::delete('/ict-equipments/{ictEquipment}', [ICTEquipmentController::class, 'destroy'])
        ->middleware('permission:it.equipment.manage')
        ->name('ict-equipments.destroy');

    Route::get('/equipment/{ictEquipment}', [ICTEquipmentController::class, 'publicShow'])
        ->name('equipment.public.show');
    Route::get('/equipment/{ictEquipment}/qr', [ICTEquipmentController::class, 'qrCode'])
        ->name('equipment.qr');
    Route::post('/ict-equipments/report/generate', [ICTEquipmentController::class, 'generateReport'])->middleware('permission:it.equipment.view|it.equipment.manage')
        ->name('ict-equipments.report.generate');

    Route::post('/ict-equipments/enrollment-token', [ICTEquipmentController::class, 'generateEnrollmentToken'])
        ->middleware('permission:it.equipment.manage')
        ->name('ict-equipments.enrollment-token');

    Route::get('/ict-equipments/enrollment-tokens', [ICTEquipmentController::class, 'listEnrollmentTokens'])
        ->middleware('permission:it.equipment.manage')
        ->name('ict-equipments.enrollment-tokens.index');

    Route::post('/ict-equipments/enrollment-token/{token}/revoke', [ICTEquipmentController::class, 'revokeEnrollmentToken'])
        ->middleware('permission:it.equipment.manage')
        ->name('ict-equipments.enrollment-token.revoke');

    Route::post('/ict-equipments/{ictEquipment}/remediate', [ICTEquipmentController::class, 'remediate'])
        ->middleware('permission:it.equipment.manage')
        ->name('ict-equipments.remediate');

    Route::get('/ict-equipments/{ictEquipment}/security', [ICTEquipmentController::class, 'security'])
        ->middleware('permission:it.equipment.view')
        ->name('ict-equipments.security');

    Route::post('/ict-equipments/{ictEquipment}/security-incidents/{incident}/confirm', [ICTEquipmentController::class, 'confirmSecurityIncident'])
        ->middleware('permission:it.equipment.manage')
        ->name('ict-equipments.security-incidents.confirm');

    Route::patch('/ict-equipments/{ictEquipment}/security-exempt', [ICTEquipmentController::class, 'toggleContainmentExempt'])
        ->middleware('permission:it.equipment.manage')
        ->name('ict-equipments.security-exempt');

    Route::post('/ict-equipments/{ictEquipment}/merge', [ICTEquipmentController::class, 'merge'])
        ->middleware('permission:it.equipment.manage')
        ->name('ict-equipments.merge');

    Route::get('/computer-labs', [ComputerLabController::class, 'index'])
        ->middleware('permission:it.equipment.view|computer_labs.book|computer_labs.manage')
        ->name('computer-labs.index');
    Route::post('/computer-labs/bookings', [ComputerLabController::class, 'storeBooking'])
        ->middleware('permission:computer_labs.book|computer_labs.manage')
        ->name('computer-labs.bookings.store');
    Route::post('/computer-labs/bookings/{booking}/approve', [ComputerLabController::class, 'approveBooking'])
        ->middleware('permission:computer_labs.manage|faculty_loading.manage')
        ->name('computer-labs.bookings.approve');
    Route::post('/computer-labs/bookings/{booking}/reject', [ComputerLabController::class, 'rejectBooking'])
        ->middleware('permission:computer_labs.manage|faculty_loading.manage')
        ->name('computer-labs.bookings.reject');
    Route::post('/computer-labs/bookings/{booking}/cancel', [ComputerLabController::class, 'cancelBooking'])
        ->middleware('permission:computer_labs.book|computer_labs.manage|faculty_loading.manage')
        ->name('computer-labs.bookings.cancel');
    Route::patch('/computer-labs/bookings/{booking}/room', [ComputerLabController::class, 'moveBooking'])
        ->middleware('permission:computer_labs.manage|faculty_loading.manage')
        ->name('computer-labs.bookings.move');
    Route::post('/computer-labs/synchronize', [ComputerLabController::class, 'synchronize'])
        ->middleware('permission:computer_labs.manage|faculty_loading.manage')
        ->name('computer-labs.synchronize');
    Route::post('/computer-labs/schedule-approvals/{term}/submit', [ComputerLabScheduleApprovalController::class, 'submit'])
        ->name('computer-labs.schedule-approvals.submit');
    Route::post('/computer-labs/schedule-approvals/{approval}/approve', [ComputerLabScheduleApprovalController::class, 'approve'])
        ->name('computer-labs.schedule-approvals.approve');
    Route::post('/computer-labs/schedule-approvals/{approval}/return', [ComputerLabScheduleApprovalController::class, 'returnForRevision'])
        ->name('computer-labs.schedule-approvals.return');
    Route::get('/computer-labs/print', [ComputerLabController::class, 'printSchedule'])
        ->middleware('permission:it.equipment.view|computer_labs.book|computer_labs.manage')
        ->name('computer-labs.print');
    Route::get('/computer-labs/{room}', [ComputerLabController::class, 'show'])
        ->middleware('permission:it.equipment.view')
        ->name('computer-labs.show');
    Route::patch('/computer-labs/equipment/{equipment}/seat', [ComputerLabController::class, 'updateSeat'])
        ->middleware('permission:it.equipment.manage')
        ->name('computer-labs.update-seat');

    // PMS History routes
    Route::post('/ict-pms-history', [ICTPMSHistoryController::class, 'store'])->middleware('permission:it.equipment.manage')
        ->name('ict-pms-history.store');

    Route::get('/ict-pms', [PMSController::class, 'index'])->middleware('permission:it.equipment.view|it.equipment.manage')
        ->name('ict-pms.index');
    Route::post('/ict-pms', [PMSController::class, 'store'])->middleware('permission:it.equipment.manage')
        ->name('ict-pms.store');
    Route::get('/ict-pms/{id}', [PMSController::class, 'show'])->middleware('permission:it.equipment.view|it.equipment.manage')
        ->name('ict-pms.show');
    Route::put('/ict-pms/{pms}', [PMSController::class, 'update'])->middleware('permission:it.equipment.manage')
        ->name('ict-pms.update');
    Route::delete('/ict-pms/{pms}', [PMSController::class, 'destroy'])->middleware('permission:it.equipment.manage')
        ->name('ict-pms.destroy');

    // Assign multiple equipment to PMS
    Route::post('/ict-pms/{pmsId}/assign-equipments', [PMSController::class, 'assignEquipments'])->middleware('permission:it.equipment.manage')
        ->name('ict-pms.assign-equipments');
    Route::get('/ict-pms/{pms}/equipments', [PMSController::class, 'showEquipments'])->middleware('permission:it.equipment.view|it.equipment.manage')
        ->name('ict-pms.show-equipments');

    // Attendance on the equipment sheet: done / not attended / removed from the schedule
    Route::middleware('permission:it.equipment.manage')->group(function () {
        Route::post('/ict-pms/{pms}/marks', [PmsAttendanceController::class, 'store'])->name('ict-pms.marks.store');
        Route::delete('/ict-pms/{pms}/marks/{mark}', [PmsAttendanceController::class, 'destroy'])->name('ict-pms.marks.destroy');
        Route::post('/ict-pms/{pms}/equipment/remove', [PmsAttendanceController::class, 'remove'])->name('ict-pms.equipment.remove');
        Route::post('/ict-pms/{pms}/equipment/restore', [PmsAttendanceController::class, 'restore'])->name('ict-pms.equipment.restore');
    });
    
    // Vehicles & Facilities management
    Route::middleware('permission:vehicles.manage')->group(function () {
        Route::get('/vehicles', [VehicleController::class, 'index'])->name('vehicles.index');
        Route::post('/vehicles', [VehicleController::class, 'store'])->name('vehicles.store');
        Route::put('/vehicles/{vehicle}', [VehicleController::class, 'update'])->name('vehicles.update');
        Route::delete('/vehicles/{vehicle}', [VehicleController::class, 'destroy'])->name('vehicles.destroy');
    });
    Route::middleware('permission:facilities.manage')->group(function () {
        // Facilities admin management
        Route::get('/facilities', [FacilityController::class, 'index'])->name('facilities.index');
        Route::post('/facilities', [FacilityController::class, 'store'])->name('facilities.store');
        Route::put('/facilities/{facility}', [FacilityController::class, 'update'])->name('facilities.update');
        Route::delete('/facilities/{facility}', [FacilityController::class, 'destroy'])->name('facilities.destroy');
    });

    Route::post('/ict-pms-history', [ICTPMSHistoryController::class, 'store'])->middleware('permission:it.equipment.manage')
        ->name('ict-pms-history.store');

    /*
    |--------------------------------------------------------------------------
    | Division Chief Approval Routes
    |--------------------------------------------------------------------------
    */
    
    Route::middleware(['auth', 'permission:it.requests.manage'])->group(function () {
    Route::get('/job-requests/for-approval', [ITJobRequestController::class, 'forApproval'])
        ->name('it.job-requests.for-approval');

    Route::post('/job-requests/{jobRequest}/division-chief-action', [ITJobRequestController::class, 'approveByDivisionChief'])
        ->name('job-requests.division-chief-action');
    });
    /*
    |--------------------------------------------------------------------------
    | OCD Approval Routes
    |--------------------------------------------------------------------------
    */
    
    Route::middleware(['auth', 'permission:it.requests.manage'])->group(function () {
    Route::get('/job-requests/ocd-approval', [ITJobRequestController::class, 'ocdApproval'])
        ->name('job-requests.ocd-approval');

    Route::post('/job-requests/{jobRequest}/ocd-action', [ITJobRequestController::class, 'approveByOCD'])
        ->name('job-requests.ocd-action');
    });
    Route::get('/job-requests/{jobRequest}', [ITJobRequestController::class, 'show'])
        ->name('job-requests.show');

    /*
    |--------------------------------------------------------------------------
    | Role-Based Routes
    |--------------------------------------------------------------------------
    */
    Route::middleware('permission:users.view')->group(function () {
        Route::get('/users', [UserController::class, 'index'])->name('users.index');
        Route::post('users', [UserController::class, 'store'])->middleware('mfa.fresh:role_ids')->name('users.store');
        Route::put('users/{id}', [UserController::class, 'update'])->name('users.update')->middleware(['permission:hr.employees.manage', 'mfa.fresh:role_ids']);
        Route::post('users/{user}/photo', [UserController::class, 'updatePhoto'])->name('users.photo.update')->middleware('permission:hr.employees.manage');
        Route::delete('users/{id}', [UserController::class, 'destroy'])->name('users.destroy')->middleware('permission:hr.employees.manage');
        Route::post('users/{user}/upload-signature', [UserController::class, 'uploadSignature'])->name('users.upload_signature')->middleware('permission:hr.employees.manage');
        Route::get('/users/inactive', [UserController::class, 'inactiveIndex'])->name('users.inactive')->middleware('permission:hr.employees.manage');
        Route::post('/users/{id}/activate', [UserController::class, 'activate'])->name('users.activate')->middleware('permission:hr.employees.manage');
        Route::redirect('/settings', '/admin/settings')->name('settings');
    });

    // Performance Management — Employee Functions. Reachable by HR and by anyone who heads a
    // division / office / academic unit; EmployeeFunctionAccess (in the controllers) enforces scope.
    Route::prefix('performance-management/employee-functions')->name('pm-employee-functions.')->group(function () {
        Route::get('/', [\App\Http\Controllers\PerformanceManagement\EmployeeFunctionOverviewController::class, 'index'])->name('index');
        Route::post('/preview-scope', [EmployeeFunctionController::class, 'previewScope'])->name('preview-scope');
        Route::post('/bulk', [EmployeeFunctionController::class, 'bulkStore'])->name('bulk-store');
        Route::get('/{user}', [EmployeeFunctionController::class, 'index'])->name('show');
        Route::post('/{user}', [EmployeeFunctionController::class, 'store'])->name('store');
        Route::put('/{user}/{employeeFunction}', [EmployeeFunctionController::class, 'update'])->name('update');
        Route::delete('/{user}/{employeeFunction}', [EmployeeFunctionController::class, 'destroy'])->name('destroy');
        Route::post('/{user}/sync', [EmployeeFunctionController::class, 'sync'])->name('sync');
        Route::post('/{user}/weight-preview', [EmployeeFunctionController::class, 'previewWeights'])->name('weight-preview');
        Route::post('/{user}/{employeeFunction}/reset-weight', [EmployeeFunctionController::class, 'resetWeight'])->name('reset-weight');
    });

    // Non-Teaching function catalogue. Manage = HR permission; preview/apply are scope-checked in the controller.
    Route::prefix('performance-management/function-catalog')->name('pm-function-catalog.')->group(function () {
        $c = \App\Http\Controllers\PerformanceManagement\FunctionCatalogController::class;
        Route::middleware('permission:pm.function_catalog.manage')->group(function () use ($c) {
            Route::post('/', [$c, 'store'])->name('store');
            Route::put('/{catalog}', [$c, 'update'])->name('update');
            Route::delete('/{catalog}', [$c, 'destroy'])->name('destroy');
        });
        Route::post('/{catalog}/preview', [$c, 'preview'])->name('preview');
        Route::post('/{catalog}/apply', [$c, 'apply'])->name('apply');
    });

    Route::middleware('permission:employee_functions.manage')->group(function () {
        Route::get('/users/{user}/functions', [EmployeeFunctionController::class, 'index'])->name('employee-functions.index');
        Route::post('/users/{user}/functions', [EmployeeFunctionController::class, 'store'])->name('employee-functions.store');
        Route::put('/users/{user}/functions/{employeeFunction}', [EmployeeFunctionController::class, 'update'])->name('employee-functions.update');
        Route::delete('/users/{user}/functions/{employeeFunction}', [EmployeeFunctionController::class, 'destroy'])->name('employee-functions.destroy');
        Route::post('/users/{user}/functions/sync', [EmployeeFunctionController::class, 'sync'])->name('employee-functions.sync');
        Route::post('/users/{user}/functions/weight-preview', [EmployeeFunctionController::class, 'previewWeights'])->name('employee-functions.weight-preview');
        Route::post('/users/{user}/functions/{employeeFunction}/reset-weight', [EmployeeFunctionController::class, 'resetWeight'])->name('employee-functions.reset-weight');
        Route::post('/employee-functions/preview-scope', [EmployeeFunctionController::class, 'previewScope'])->name('employee-functions.preview-scope');
        Route::post('/employee-functions/bulk', [EmployeeFunctionController::class, 'bulkStore'])->name('employee-functions.bulk-store');
    });

    // Roles & Divisions — was nested inside the users.view group above (wrong
    // permission inherited); split out so it's gated on its own permission.
    Route::middleware('permission:roles.assign')->group(function () {
        Route::redirect('/users-roles', '/admin/access?tab=roles')->name('roles.index');
        Route::post('users-roles', [RolesController::class, 'store'])->middleware('mfa.fresh')->name('roles.store');
        Route::put('users-roles/{id}', [RolesController::class, 'update'])->middleware('mfa.fresh')->name('roles.update');
        Route::delete('users-roles/{id}', [RolesController::class, 'destroy'])->middleware('mfa.fresh')->name('roles.destroy');

        Route::get('/users-division', [RolesController::class, 'showDivisions'])->name('roles.divisions');
        Route::post('users-divisions', [RolesController::class, 'storeDivision'])->name('roles.divisions_store');
        Route::put('users-divisions/{id}', [RolesController::class, 'updateDivision'])->name('roles.division_update');
        Route::post('users-divisions/{division}/upload-signature', [RolesController::class, 'uploadSignature'])->name('roles.divisions.upload_signature');
    });

    // Report Center — catalog needs any report permission; each report enforces its own category permission.
    Route::middleware('permission:reports.view|reports.hr|reports.attendance|reports.leave|reports.payroll')->group(function () {
        Route::get('/reports', [\App\Http\Controllers\Reports\ReportCenterController::class, 'index'])->name('reports.index');
        Route::get('/reports/view/{key}', [\App\Http\Controllers\Reports\ReportCenterController::class, 'show'])->name('reports.show');
        Route::get('/reports/view/{key}/export/{format}', [\App\Http\Controllers\Reports\ReportCenterController::class, 'export'])
            ->whereIn('format', ['csv', 'xlsx', 'pdf'])->name('reports.export');
        Route::post('/reports/view/{key}/favorite', [\App\Http\Controllers\Reports\ReportCenterController::class, 'favorite'])->name('reports.favorite');
    });
    Route::get('/reports/audit-logs', [\App\Http\Controllers\Reports\AuditLogController::class, 'index'])->name('reports.audit_logs')->middleware('permission:roles.assign');
    Route::get('/reports/student-audit-logs', [\App\Http\Controllers\Reports\StudentAuditLogController::class, 'index'])->name('reports.student_audit_logs')->middleware('permission:roles.assign');

    // Agency Org Outcome — same reason, split out of the users.view group.
    Route::middleware('permission:ipcr.view')->group(function () {
        Route::get('/agency-outcomes', [AgencyOutcomeController::class, 'index'])->name('outcome.index');
        Route::post('agency-outcomes', [AgencyOutcomeController::class, 'store'])->name('outcome.store');
        Route::put('agency-outcomes/{id}', [AgencyOutcomeController::class, 'update'])->name('outcome.update');
        Route::delete('agency-outcomes/{id}', [AgencyOutcomeController::class, 'destroy'])->name('outcome.destroy');

        Route::get('/dost-strategic-plan', [DostStrategicPlanController::class, 'index'])->name('dost-strategic-plan.index');

        Route::post('dost-pillars', [DostPillarController::class, 'store'])->name('dost-pillars.store');
        Route::put('dost-pillars/{dostPillar}', [DostPillarController::class, 'update'])->name('dost-pillars.update');
        Route::delete('dost-pillars/{dostPillar}', [DostPillarController::class, 'destroy'])->name('dost-pillars.destroy');

        Route::post('dost-strategies', [DostStrategyController::class, 'store'])->name('dost-strategies.store');
        Route::put('dost-strategies/{dostStrategy}', [DostStrategyController::class, 'update'])->name('dost-strategies.update');
        Route::delete('dost-strategies/{dostStrategy}', [DostStrategyController::class, 'destroy'])->name('dost-strategies.destroy');

        Route::post('dost-sub-strategies', [DostSubStrategyController::class, 'store'])->name('dost-sub-strategies.store');
        Route::put('dost-sub-strategies/{dostSubStrategy}', [DostSubStrategyController::class, 'update'])->name('dost-sub-strategies.update');
        Route::delete('dost-sub-strategies/{dostSubStrategy}', [DostSubStrategyController::class, 'destroy'])->name('dost-sub-strategies.destroy');
    });

    // Shared DOST chain-builder — used by both the DOST Strategic Plan page
    // and OPCR's indicator tagging wizard, so it's gated on either permission.
    Route::middleware('permission:ipcr.view|opcr.manage')->group(function () {
        Route::post('dost-chain', [DostChainController::class, 'store'])->name('dost-chain.store');
    });

    // OPCR — Office Performance Commitment and Review (campus-level).
    Route::middleware('permission:opcr.view|opcr.manage')->group(function () {
        Route::get('/opcr', [\App\Http\Controllers\OPCR\OpcrController::class, 'index'])->name('opcr.index');
        Route::get('/opcr/{fiscalYear}/pdf', [\App\Http\Controllers\OPCR\OpcrController::class, 'pdf'])->name('opcr.pdf');

        Route::middleware('permission:opcr.manage')->group(function () {
            Route::put('/opcr-settings', [\App\Http\Controllers\OPCR\OpcrController::class, 'updateSettings'])->name('opcr-settings.update');
            Route::post('/opcr/clone', [\App\Http\Controllers\OPCR\OpcrController::class, 'clone'])->name('opcr.clone');

            Route::put('/opcr-indicators/{opcrIndicator}', [\App\Http\Controllers\OPCR\OpcrIndicatorController::class, 'update'])->name('opcr-indicators.update');
            Route::put('/opcr-indicators/{opcrIndicator}/actual', [\App\Http\Controllers\OPCR\OpcrIndicatorController::class, 'updateActual'])->name('opcr-indicators.actual');
            Route::put('/opcr-indicators/{opcrIndicator}/rating', [\App\Http\Controllers\OPCR\OpcrIndicatorController::class, 'updateRating'])->name('opcr-indicators.rating');
            Route::put('/opcr-indicators/{opcrIndicator}/accomplishment', [\App\Http\Controllers\OPCR\OpcrIndicatorController::class, 'updateAccomplishment'])->name('opcr-indicators.accomplishment');
        });
    });

// Performance Management — Committees & Special Assignments (open to any authenticated user; controller handles auth)
Route::middleware(['auth', 'pshs.email'])->group(function () {
    Route::prefix('performance-management/committees')->name('pm-committees.')->group(function () {
        // Catalog + assignment CRUD + compliance: every one of these methods
        // already unconditionally calls $this->authorize('faculty_loading.manage')
        // or an equivalent hasAnyRole admin check internally — this route-level
        // gate matches that exactly, so a misconfigured/future controller
        // change can't accidentally rely on the route alone.
        // NOTE: every static-segment GET here (compliance, search-issuances,
        // load-conflict-check) MUST be declared before the '/{committee}'
        // wildcard show() route below, or Laravel's route matcher greedily
        // binds them to {committee} first and 404s on failed model lookup
        // (e.g. Committee::find('load-conflict-check')) before ever reaching
        // the intended handler.
        // Catalog lifecycle: committees.manage (permission, not role names).
        Route::middleware('permission:committees.manage')->group(function () {
            Route::post('/catalog',                     [\App\Http\Controllers\PerformanceManagement\CommitteeAssignmentController::class, 'storeCommittee'])->name('catalog.store');
            Route::put('/catalog/{committee}',          [\App\Http\Controllers\PerformanceManagement\CommitteeAssignmentController::class, 'updateCommittee'])->name('catalog.update');
            Route::delete('/catalog/{committee}',       [\App\Http\Controllers\PerformanceManagement\CommitteeAssignmentController::class, 'destroyCommittee'])->name('catalog.destroy');
            Route::post('/catalog/{committee}/revoke',  [\App\Http\Controllers\PerformanceManagement\CommitteeAssignmentController::class, 'revokeCommittee'])->name('catalog.revoke');
            Route::post('/catalog/{committee}/amend',   [\App\Http\Controllers\PerformanceManagement\CommitteeAssignmentController::class, 'amendCommittee'])->name('catalog.amend');
            Route::post('/catalog/{committee}/carry-over', [\App\Http\Controllers\PerformanceManagement\CommitteeAssignmentController::class, 'carryOver'])->name('catalog.carry-over');
        });

        // Faculty-load side of committees: per-term assignments, compliance, load-conflict check.
        Route::middleware('permission:faculty_loading.manage')->group(function () {
            Route::get('/compliance',                   [\App\Http\Controllers\PerformanceManagement\CommitteeAssignmentController::class, 'compliance'])->name('compliance');
            Route::get('/load-conflict-check',           [\App\Http\Controllers\PerformanceManagement\CommitteeAssignmentController::class, 'loadConflictCheck'])->name('load-conflict-check');
            Route::post('/',                            [\App\Http\Controllers\PerformanceManagement\CommitteeAssignmentController::class, 'store'])->name('store');
            Route::put('/{committeeAssignment}',        [\App\Http\Controllers\PerformanceManagement\CommitteeAssignmentController::class, 'update'])->name('update');
            Route::delete('/{committeeAssignment}',     [\App\Http\Controllers\PerformanceManagement\CommitteeAssignmentController::class, 'destroy'])->name('destroy');
            Route::put('/{committeeAssignment}/plans',  [\App\Http\Controllers\PerformanceManagement\CommitteeAssignmentController::class, 'syncPlans'])->name('plans.sync');
        });

        // Read + chair actions: every active employee holds committees.my (self-service); the controller scopes
        // what they see to their own committees unless they hold committees.view / committees.manage.
        // The '/{committee}' wildcard show() route MUST be declared last (static GET segments above it).
        Route::middleware('permission:committees.my|committees.view|committees.manage|accomplishments.view|faculty_loading.manage')->group(function () {
            Route::get('/',                             [\App\Http\Controllers\PerformanceManagement\CommitteeAssignmentController::class, 'index'])->name('index');
            Route::get('/my',                           [\App\Http\Controllers\PerformanceManagement\CommitteeAssignmentController::class, 'myCommittees'])->name('my');
            Route::get('/search-issuances',              [\App\Http\Controllers\PerformanceManagement\CommitteeAssignmentController::class, 'searchIssuances'])->name('search-issuances')->middleware('permission:committees.manage');
            Route::get('/catalog/{committee}/export/pdf',   [\App\Http\Controllers\PerformanceManagement\CommitteeAssignmentController::class, 'exportRosterPdf'])->name('catalog.export.pdf');
            Route::get('/catalog/{committee}/export/excel', [\App\Http\Controllers\PerformanceManagement\CommitteeAssignmentController::class, 'exportRosterExcel'])->name('catalog.export.excel');
            Route::get('/assignments/{committeeAssignment}/evidence', [\App\Http\Controllers\PerformanceManagement\CommitteeAssignmentController::class, 'assignmentEvidence'])->name('assignments.evidence');
            Route::post('/{committeeAssignment}/rate',  [\App\Http\Controllers\PerformanceManagement\CommitteeAssignmentController::class, 'rateAssignment'])->name('rate');
            Route::post('/{committee}/members',            [\App\Http\Controllers\PerformanceManagement\CommitteeAssignmentController::class, 'addMember'])->name('members.store');
            Route::delete('/{committee}/members/{user}',   [\App\Http\Controllers\PerformanceManagement\CommitteeAssignmentController::class, 'removeMember'])->name('members.destroy');
            Route::put('/{committee}/members/{user}/term', [\App\Http\Controllers\PerformanceManagement\CommitteeAssignmentController::class, 'updateMemberTerm'])->name('members.term');

            // Meetings
            Route::post('/{committee}/meetings',                          [\App\Http\Controllers\PerformanceManagement\CommitteeMeetingController::class, 'store'])->name('meetings.store');
            Route::put('/{committee}/meetings/{meeting}',                 [\App\Http\Controllers\PerformanceManagement\CommitteeMeetingController::class, 'update'])->name('meetings.update');
            Route::delete('/{committee}/meetings/{meeting}',              [\App\Http\Controllers\PerformanceManagement\CommitteeMeetingController::class, 'destroy'])->name('meetings.destroy');
            Route::post('/{committee}/meetings/{meeting}/attendance',     [\App\Http\Controllers\PerformanceManagement\CommitteeMeetingController::class, 'attendance'])->name('meetings.attendance');
            Route::post('/{committee}/meetings/{meeting}/minutes',        [\App\Http\Controllers\PerformanceManagement\CommitteeMeetingController::class, 'minutes'])->name('meetings.minutes');
            Route::post('/{committee}/meetings/{meeting}/action-items',   [\App\Http\Controllers\PerformanceManagement\CommitteeMeetingController::class, 'actionItem'])->name('meetings.action-items');
            Route::get('/{committee}/meetings/{meeting}/minutes-file',    [\App\Http\Controllers\PerformanceManagement\CommitteeMeetingController::class, 'minutesFile'])->name('meetings.minutes-file');

            // Documents (base64 JSON upload; private S3 served through a proxy route)
            Route::post('/{committee}/documents',                [\App\Http\Controllers\PerformanceManagement\CommitteeDocumentController::class, 'store'])->name('documents.store');
            Route::get('/{committee}/documents/{document}',      [\App\Http\Controllers\PerformanceManagement\CommitteeDocumentController::class, 'show'])->name('documents.show');
            Route::delete('/{committee}/documents/{document}',   [\App\Http\Controllers\PerformanceManagement\CommitteeDocumentController::class, 'destroy'])->name('documents.destroy');

            // Committee-issued issuances + committee-owned issuance types
            Route::get('/{committee}/issuances/create',           [\App\Http\Controllers\PerformanceManagement\CommitteeIssuanceController::class, 'create'])->name('issuances.create');
            Route::post('/{committee}/issuances',                 [\App\Http\Controllers\PerformanceManagement\CommitteeIssuanceController::class, 'store'])->name('issuances.store');
            Route::get('/{committee}/issuances/{issuance}/edit',  [\App\Http\Controllers\PerformanceManagement\CommitteeIssuanceController::class, 'edit'])->name('issuances.edit');
            Route::put('/{committee}/issuances/{issuance}',       [\App\Http\Controllers\PerformanceManagement\CommitteeIssuanceController::class, 'update'])->name('issuances.update');
            Route::post('/{committee}/issuances/{issuance}/submit',  [\App\Http\Controllers\PerformanceManagement\CommitteeIssuanceController::class, 'submit'])->name('issuances.submit');
            Route::delete('/{committee}/issuances/{issuance}',    [\App\Http\Controllers\PerformanceManagement\CommitteeIssuanceController::class, 'destroy'])->name('issuances.destroy');
            Route::post('/{committee}/issuance-types',            [\App\Http\Controllers\PerformanceManagement\CommitteeIssuanceController::class, 'storeType'])->name('issuance-types.store');
            Route::put('/{committee}/issuance-types/{code}',      [\App\Http\Controllers\PerformanceManagement\CommitteeIssuanceController::class, 'updateType'])->name('issuance-types.update');
            Route::delete('/{committee}/issuance-types/{code}',   [\App\Http\Controllers\PerformanceManagement\CommitteeIssuanceController::class, 'destroyType'])->name('issuance-types.destroy');
            Route::put('/{committee}/issuance-code',              [\App\Http\Controllers\PerformanceManagement\CommitteeIssuanceController::class, 'updateCode'])->name('issuance-code.update');

            Route::get('/{committee}',                  [\App\Http\Controllers\PerformanceManagement\CommitteeAssignmentController::class, 'show'])->name('show');
        });
    });

    // Committee task board (shared by the PM and Faculty Loading committee pages)
    Route::post('/committees/{committee}/tasks', [\App\Http\Controllers\CommitteeTaskController::class, 'store'])->name('committee-tasks.store');
    Route::put('/committees/{committee}/tasks/reorder', [\App\Http\Controllers\CommitteeTaskController::class, 'reorder'])->name('committee-tasks.reorder');
    Route::put('/committee-tasks/{task}', [\App\Http\Controllers\CommitteeTaskController::class, 'update'])->name('committee-tasks.update');
    Route::put('/committee-tasks/{task}/status', [\App\Http\Controllers\CommitteeTaskController::class, 'updateStatus'])->name('committee-tasks.status');
    Route::post('/committee-tasks/{task}/updates', [\App\Http\Controllers\CommitteeTaskController::class, 'storeUpdate'])->name('committee-tasks.updates.store');
    Route::delete('/committee-tasks/{task}', [\App\Http\Controllers\CommitteeTaskController::class, 'destroy'])->name('committee-tasks.destroy');

    Route::get('/performance-management/special-assignments', [\App\Http\Controllers\SpecialAssignmentPerformanceController::class, 'index'])->name('pm-special-assignments.index');
    Route::post('/performance-management/special-assignments', [\App\Http\Controllers\SpecialAssignmentPerformanceController::class, 'store'])->name('pm-special-assignments.store');
    Route::put('/performance-management/special-assignments/{specialAssignment}', [\App\Http\Controllers\SpecialAssignmentPerformanceController::class, 'update'])->name('pm-special-assignments.update');
    Route::delete('/performance-management/special-assignments/{specialAssignment}', [\App\Http\Controllers\SpecialAssignmentPerformanceController::class, 'destroy'])->name('pm-special-assignments.destroy');
    Route::get('/performance-management/special-assignments/{specialAssignment}', [\App\Http\Controllers\SpecialAssignmentPerformanceController::class, 'show'])->name('pm-special-assignments.show');
    Route::post('/performance-management/special-assignments/{specialAssignment}/members/{member}/accomplishment', [\App\Http\Controllers\SpecialAssignmentPerformanceController::class, 'saveMemberAccomplishment'])->name('pm-special-assignments.member-accomplishment');
    Route::post('/performance-management/special-assignments/{specialAssignment}/members/{member}/rate', [\App\Http\Controllers\SpecialAssignmentPerformanceController::class, 'rateMember'])->name('pm-special-assignments.rate-member');

    // My Accomplishments
    Route::get('/performance-management/my-accomplishments', [\App\Http\Controllers\AccomplishmentController::class, 'index'])->name('my-accomplishments.index');
    Route::post('/performance-management/my-accomplishments', [\App\Http\Controllers\AccomplishmentController::class, 'store'])->name('my-accomplishments.store');
    Route::put('/performance-management/my-accomplishments/{accomplishment}', [\App\Http\Controllers\AccomplishmentController::class, 'update'])->name('my-accomplishments.update');
    Route::delete('/performance-management/my-accomplishments/{accomplishment}', [\App\Http\Controllers\AccomplishmentController::class, 'destroy'])->name('my-accomplishments.destroy');
    Route::post('/performance-management/my-accomplishments/{accomplishment}/photos', [\App\Http\Controllers\AccomplishmentController::class, 'uploadPhoto'])->name('my-accomplishments.upload-photo');
    Route::delete('/performance-management/my-accomplishments/photos/{photo}', [\App\Http\Controllers\AccomplishmentController::class, 'deletePhoto'])->name('my-accomplishments.delete-photo');
    Route::get('/performance-management/my-accomplishments/monthly-report', [\App\Http\Controllers\AccomplishmentController::class, 'monthlyReport'])->name('my-accomplishments.monthly-report');
    Route::get('/performance-management/my-accomplishments/photos/{photo}/file', [\App\Http\Controllers\AccomplishmentController::class, 'proofFile'])->name('my-accomplishments.photos.file');
    Route::post('/performance-management/my-accomplishments/pull-into-ipcr', [\App\Http\Controllers\AccomplishmentController::class, 'pullIntoIpcr'])->name('my-accomplishments.pull-into-ipcr');
    Route::post('/performance-management/my-accomplishments/committee-updates/import-all', [\App\Http\Controllers\AccomplishmentController::class, 'importAllCommitteeUpdates'])->name('my-accomplishments.committee-updates.import-all');
    Route::post('/performance-management/my-accomplishments/committee-updates/{update}/import', [\App\Http\Controllers\AccomplishmentController::class, 'importCommitteeUpdate'])->name('my-accomplishments.committee-updates.import');

    // My Unit (Unit Head IPCR review)
    Route::get('/performance-management/my-unit', [\App\Http\Controllers\MyUnitIPCRController::class, 'index'])->name('my-unit-ipcr.index');
    Route::get('/performance-management/my-unit/{id}', [\App\Http\Controllers\MyUnitIPCRController::class, 'show'])->name('my-unit-ipcr.show');

    // Rate accomplishments — open to any auth user; controller enforces per-plan authorization
    Route::put('/division-chief-employee-ipcr-plan/{ipcr}/{plan}/rate', [\App\Http\Controllers\DivisionChiefIPCRController::class, 'rateIPCRPlan'])->name('division-chief-employee-ipcr-plan.rateIPCRPlan');
});

// Lightweight users JSON endpoint for dropdowns (authenticated)
Route::middleware('auth')->get('/api/users/select', [UserController::class, 'selectList'])->name('users.select');

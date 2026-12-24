<?php

use App\Http\Controllers\VehicleRequestController;
use App\Http\Controllers\WorkRequestController;
use Illuminate\Support\Facades\Route;

    // ── EGCU Student Cumulative Records ───────────────────────────────────────
    Route::get('/guidance/cumulative-records', [\App\Http\Controllers\Guidance\CumulativeRecordController::class, 'index'])
        ->name('guidance.cumulative.index')
        ->middleware('permission:guidance.cumulative.view');
    Route::get('/guidance/cumulative-records/{pisaySystemID}', [\App\Http\Controllers\Guidance\CumulativeRecordController::class, 'show'])
        ->name('guidance.cumulative.show')
        ->middleware('permission:guidance.cumulative.view')
        ->where('pisaySystemID', '[A-Za-z0-9\-]+');

    // ── Student Medical Records ───────────────────────────────────────────────
    Route::get('/students/health', [\App\Http\Controllers\StudentHealth\StudentHealthController::class, 'index'])
        ->name('students.health.index')
        ->middleware('permission:students.health.view');
    Route::get('/students/health/{pisaySystemID}', [\App\Http\Controllers\StudentHealth\StudentHealthController::class, 'show'])
        ->name('students.health.show')
        ->middleware('permission:students.health.view')
        ->where('pisaySystemID', '[A-Za-z0-9\-]+');

    Route::get('/work-requests/{workRequest}/print', [WorkRequestController::class, 'print'])
        ->name('work-requests.print')
        ->middleware('permission:facilities.manage');

    // Division chief approve/decline via signed links for Work Requests
    Route::get('/work-requests/{workRequest}/approve/{chief}', [\App\Http\Controllers\EmailApprovalLinkController::class, 'open'])
        ->name('work-requests.approve')
        ->middleware(['signed']);

    // Authenticated in-app approve/decline
    Route::post('/work-requests/{workRequest}/approve', [\App\Http\Controllers\WorkRequestController::class, 'approveInApp'])->name('work-requests.approve.inapp')->middleware('permission:facilities.dc-approve');
    Route::post('/work-requests/{workRequest}/decline', [\App\Http\Controllers\WorkRequestController::class, 'declineInApp'])->name('work-requests.decline.inapp')->middleware('permission:facilities.dc-approve');

    // Authenticated in-app approve/decline by GSU Head
    Route::post('/work-requests/{workRequest}/gsu-approve', [\App\Http\Controllers\WorkRequestController::class, 'approveInAppGSU'])->name('work-requests.gsu-approve.inapp')->middleware('permission:facilities.manage');
    Route::post('/work-requests/{workRequest}/gsu-decline', [\App\Http\Controllers\WorkRequestController::class, 'declineInAppGSU'])->name('work-requests.gsu-decline.inapp')->middleware('permission:facilities.manage');

    Route::get('/work-requests/{workRequest}/decline/{chief}', [\App\Http\Controllers\WorkRequestController::class, 'showDeclineForm'])
        ->name('work-requests.decline')
        ->middleware(['signed', 'link-recipient']);

    Route::post('/work-requests/{workRequest}/decline/{chief}', [\App\Http\Controllers\WorkRequestController::class, 'submitDecline'])
        ->name('work-requests.decline.submit')
        ->middleware(['signed', 'link-recipient']);
    // FAD approval signed routes
    Route::get('/work-requests/{workRequest}/fad/approve/{chief}', [\App\Http\Controllers\EmailApprovalLinkController::class, 'open'])
        ->name('work-requests.fad.approve')
        ->middleware(['signed']);

    // GSU Head approval routes (signed links)
    Route::get('/work-requests/{workRequest}/gsu/approve/{gsu}', [\App\Http\Controllers\WorkRequestController::class, 'approveByGSUHead'])->name('work-requests.gsu.approve')->middleware(['signed', 'link-recipient']);
    Route::get('/work-requests/{workRequest}/gsu/decline/{gsu}', [\App\Http\Controllers\WorkRequestController::class, 'showGSUDeclineForm'])->name('work-requests.gsu.decline')->middleware(['signed', 'link-recipient']);
    Route::post('/work-requests/{workRequest}/gsu/decline/{gsu}', [\App\Http\Controllers\WorkRequestController::class, 'submitGSUDecline'])->name('work-requests.gsu.decline.submit')->middleware(['signed', 'link-recipient']);

    Route::get('/work-requests/{workRequest}/fad/decline/{chief}', [\App\Http\Controllers\WorkRequestController::class, 'showFADDeclineForm'])
        ->name('work-requests.fad.decline')
        ->middleware(['signed', 'link-recipient']);

    Route::post('/work-requests/{workRequest}/fad/decline/{chief}', [\App\Http\Controllers\WorkRequestController::class, 'submitFADDecline'])
        ->name('work-requests.fad.decline.submit')
        ->middleware(['signed', 'link-recipient']);
    // Service Requests
    Route::get('/service-requests', [\App\Http\Controllers\ServiceRequestController::class, 'index'])->name('service-requests.index');
    Route::post('/service-requests', [\App\Http\Controllers\ServiceRequestController::class, 'store'])->name('service-requests.store');
    // In-app approval endpoints for Division Chief (named .inapp to avoid collision with signed email routes)
    Route::post('/service-requests/{serviceRequest}/approve', [\App\Http\Controllers\ServiceRequestController::class, 'approveInApp'])->name('service-requests.approve.inapp')->middleware('permission:facilities.dc-approve');
    Route::post('/service-requests/{serviceRequest}/decline', [\App\Http\Controllers\ServiceRequestController::class, 'declineInApp'])->name('service-requests.decline.inapp')->middleware('permission:facilities.dc-approve');
    Route::put('/service-requests/{serviceRequest}', [\App\Http\Controllers\ServiceRequestController::class, 'update'])->name('service-requests.update');
    Route::delete('/service-requests/{serviceRequest}', [\App\Http\Controllers\ServiceRequestController::class, 'destroy'])->name('service-requests.destroy');
    // Procurement (PR, ORS, DV) — see routes/procurement.php
    // Driver assignment API
    // Driver assignment is GSU Head / Administrator only (same rule as the UI's can.approveGsu, see RequestAccess::payload).
    Route::middleware('role:GSU Head|Administrator')->group(function () {
        Route::get('/api/drivers', [\App\Http\Controllers\DriverController::class, 'index'])->name('api.drivers.index');
        Route::post('/vehicle-requests/{vehicleRequest}/assign-driver', [\App\Http\Controllers\DriverController::class, 'assign'])->name('vehicle-requests.assign-driver');
    });
    // Division chief approval via signed link
    // Signed approval link: includes the approver id so the link can be used from email
    Route::get('/vehicle-requests/{vehicleRequest}/approve/{chief}', [\App\Http\Controllers\EmailApprovalLinkController::class, 'open'])
        ->name('vehicle-requests.approve')
        ->middleware(['signed']);

    // FAD approval via signed link (sent to FAD users)
    Route::get('/vehicle-requests/{vehicleRequest}/fad/approve/{fad}', [\App\Http\Controllers\EmailApprovalLinkController::class, 'open'])
        ->name('vehicle-requests.fad.approve')
        ->middleware(['signed']);

    Route::get('/vehicle-requests/{vehicleRequest}/fad/decline/{fad}', [VehicleRequestController::class, 'fadDeclineByEmail'])
        ->name('vehicle-requests.fad.decline')
        ->middleware(['signed', 'link-recipient']);

    // OCD approval via signed link (sent to OCD users)
    Route::get('/vehicle-requests/{vehicleRequest}/ocd/approve/{ocd}', [\App\Http\Controllers\EmailApprovalLinkController::class, 'open'])
        ->name('vehicle-requests.ocd.approve')
        ->middleware(['signed']);

    Route::get('/vehicle-requests/{vehicleRequest}/ocd/decline/{ocd}', [VehicleRequestController::class, 'showOcdDeclineForm'])
        ->name('vehicle-requests.ocd.decline')
        ->middleware(['signed', 'link-recipient']);

    Route::post('/vehicle-requests/{vehicleRequest}/ocd/decline/{ocd}', [VehicleRequestController::class, 'submitOcdDecline'])
        ->name('vehicle-requests.ocd.decline.submit')
        ->middleware(['signed', 'link-recipient']);

    // Print trip ticket
    Route::get('/vehicle-requests/{vehicleRequest}/print', [VehicleRequestController::class, 'printTicket'])
        ->name('vehicle-requests.print')
        ->middleware('permission:vehicles.manage');

    // Decline flow (signed): show decline form and submit decline
    Route::get('/vehicle-requests/{vehicleRequest}/decline/{chief}', [VehicleRequestController::class, 'showDeclineForm'])
        ->name('vehicle-requests.decline')
        ->middleware(['signed', 'link-recipient']);

    // Facility Requests: Division chief approve/decline via signed links
    Route::get('/facility-requests/{facilityRequest}/approve/{chief}', [\App\Http\Controllers\EmailApprovalLinkController::class, 'open'])
        ->name('facility-requests.approve')
        ->middleware(['signed']);

    Route::get('/facility-requests/{facilityRequest}/decline/{chief}', [\App\Http\Controllers\FacilityRequestController::class, 'showDeclineForm'])
        ->name('facility-requests.decline')
        ->middleware(['signed', 'link-recipient']);

    Route::post('/facility-requests/{facilityRequest}/decline/{chief}', [\App\Http\Controllers\FacilityRequestController::class, 'submitDecline'])
        ->name('facility-requests.decline.submit')
        ->middleware(['signed', 'link-recipient']);

    // OCD approval via signed link (sent to OCD users)
    // GSU Head approval via signed link (sent to GSU Head users)
    Route::get('/facility-requests/{facilityRequest}/gsu/approve/{gsu}', [\App\Http\Controllers\FacilityRequestController::class, 'approveByGSU'])
        ->name('facility-requests.gsu.approve')
        ->middleware(['signed', 'link-recipient']);

    // FAD approval signed routes (sent to FAD Chief users after Division Chief approval)
    Route::get('/facility-requests/{facilityRequest}/fad/approve/{chief}', [\App\Http\Controllers\EmailApprovalLinkController::class, 'facilityFad'])
        ->name('facility-requests.fad.approve')
        ->middleware(['signed']);

    Route::get('/facility-requests/{facilityRequest}/fad/decline/{chief}', [\App\Http\Controllers\FacilityRequestController::class, 'showFadDeclineForm'])
        ->name('facility-requests.fad.decline')
        ->middleware(['signed', 'link-recipient']);

    Route::post('/facility-requests/{facilityRequest}/fad/decline/{chief}', [\App\Http\Controllers\FacilityRequestController::class, 'submitFadDecline'])
        ->name('facility-requests.fad.decline.submit')
        ->middleware(['signed', 'link-recipient']);


    // Service Requests: Division chief approve/decline via signed links
    Route::get('/service-requests/{serviceRequest}/approve/{chief}', [\App\Http\Controllers\EmailApprovalLinkController::class, 'open'])
        ->name('service-requests.approve')
        ->middleware(['signed']);

    Route::get('/service-requests/{serviceRequest}/decline/{chief}', [\App\Http\Controllers\ServiceRequestController::class, 'showDeclineForm'])
        ->name('service-requests.decline')
        ->middleware(['signed', 'link-recipient']);

    Route::post('/service-requests/{serviceRequest}/decline/{chief}', [\App\Http\Controllers\ServiceRequestController::class, 'submitDecline'])
        ->name('service-requests.decline.submit')
        ->middleware(['signed', 'link-recipient']);

    Route::get('/service-requests/{serviceRequest}/gsu/approve/{gsu}', [\App\Http\Controllers\ServiceRequestController::class, 'approveByGSU'])
        ->name('service-requests.gsu.approve')
        ->middleware(['signed', 'link-recipient']);

    // FAD approval signed routes (sent to FAD Chief users after Division Chief approval)
    Route::get('/service-requests/{serviceRequest}/fad/approve/{chief}', [\App\Http\Controllers\EmailApprovalLinkController::class, 'open'])
        ->name('service-requests.fad.approve')
        ->middleware(['signed']);

    Route::get('/service-requests/{serviceRequest}/fad/decline/{chief}', [\App\Http\Controllers\ServiceRequestController::class, 'showFadDeclineForm'])
        ->name('service-requests.fad.decline')
        ->middleware(['signed', 'link-recipient']);

    Route::post('/service-requests/{serviceRequest}/fad/decline/{chief}', [\App\Http\Controllers\ServiceRequestController::class, 'submitFadDecline'])
        ->name('service-requests.fad.decline.submit')
        ->middleware(['signed', 'link-recipient']);

    Route::get('/service-requests/{serviceRequest}/gsu/decline/{gsu}', [\App\Http\Controllers\ServiceRequestController::class, 'showDeclineForm'])
        ->name('service-requests.gsu.decline')
        ->middleware(['signed', 'link-recipient']);

    Route::post('/service-requests/{serviceRequest}/gsu/decline/{gsu}', [\App\Http\Controllers\ServiceRequestController::class, 'submitDecline'])
        ->name('service-requests.gsu.decline.submit')
        ->middleware(['signed', 'link-recipient']);

    // Print service request
    Route::get('/service-requests/{serviceRequest}/print', [\App\Http\Controllers\ServiceRequestController::class, 'printTicket'])
        ->name('service-requests.print')
        ->middleware('permission:facilities.manage');

    Route::get('/facility-requests/{facilityRequest}/gsu/decline/{gsu}', [\App\Http\Controllers\FacilityRequestController::class, 'showGsuDeclineForm'])
        ->name('facility-requests.gsu.decline')
        ->middleware(['signed', 'link-recipient']);

    Route::post('/facility-requests/{facilityRequest}/gsu/decline/{gsu}', [\App\Http\Controllers\FacilityRequestController::class, 'submitGsuDecline'])
        ->name('facility-requests.gsu.decline.submit')
        ->middleware(['signed', 'link-recipient']);

    // Messengerial: Division chief approve/decline via signed links (sent by email)
    Route::get('/messengerial/{messengerialRequest}/approve/{chief}', [\App\Http\Controllers\EmailApprovalLinkController::class, 'open'])
        ->name('messengerial.approve')
        ->middleware(['signed']);

    Route::get('/messengerial/{messengerialRequest}/decline/{chief}', [\App\Http\Controllers\MessengerialController::class, 'showDeclineForm'])
        ->name('messengerial.decline')
        ->middleware(['signed', 'link-recipient']);

    Route::post('/messengerial/{messengerialRequest}/decline/{chief}', [\App\Http\Controllers\MessengerialController::class, 'submitDecline'])
        ->name('messengerial.decline.submit')
        ->middleware(['signed', 'link-recipient']);

    // Print messengerial request (Administrator, Records, or the requester)
    Route::get('/messengerial/{messengerialRequest}/print', [\App\Http\Controllers\MessengerialController::class, 'printTicket'])
        ->name('messengerial.print');

    // Upload proof of delivery (base64 JSON — Cloudflare blocks multipart)
    Route::post('/messengerial/{messengerialRequest}/upload-proof', [\App\Http\Controllers\MessengerialController::class, 'uploadProof'])
        ->name('messengerial.upload_proof')
        ->middleware('permission:documents.approve');

    // View/stream proof PDF from S3 (authenticated proxy — S3 bucket is private)
    Route::get('/messengerial/{messengerialRequest}/proof', [\App\Http\Controllers\MessengerialController::class, 'viewProof'])
        ->name('messengerial.proof');

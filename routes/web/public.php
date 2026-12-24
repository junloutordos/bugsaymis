<?php

use App\Http\Controllers\ITJobRequestController;
use App\Http\Controllers\AtlasGoDownloadController;
use App\Http\Controllers\DynaDownloadController;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use App\Http\Controllers\Auth\GoogleAuthController;
use App\Http\Controllers\LibraryKioskController;

Route::get('/health', fn () => response()->json(['status' => 'ok']))->name('health');


// Digest emails — no-login links, authorised by their signature (expires after 90 days)
Route::middleware(['signed', 'throttle:30,1'])->group(function () {
    Route::get('/digest/unsubscribe/{user}/{type}', [\App\Http\Controllers\DigestPublicController::class, 'show'])->name('digest.unsubscribe.show');
    Route::post('/digest/unsubscribe/{user}/{type}', [\App\Http\Controllers\DigestPublicController::class, 'store'])->name('digest.unsubscribe.store');
    Route::get('/digest/view/{delivery}', [\App\Http\Controllers\DigestPublicController::class, 'view'])->name('digest.view');
});

// Developer portfolio — public, no auth
Route::get('/developer', fn () => inertia('Developer'))->name('developer');

// AtlasGo mobile app — public direct-download (sideload) while Play Store listing is pending
Route::get('/downloads/atlasgo', [AtlasGoDownloadController::class, 'download'])->name('atlasgo.download');

// Dyna macOS app — Sparkle auto-update feed + signed release DMG download, both public/no-auth
Route::get('/downloads/dyna/appcast.xml', [DynaDownloadController::class, 'appcast'])->name('dyna.appcast');
Route::get('/downloads/dyna/download/{filename}', [DynaDownloadController::class, 'download'])->name('dyna.download');

// Data Privacy Policy — public, no auth (required by app store listings)
Route::get('/privacy-policy', [\App\Http\Controllers\Policy\PolicyPageController::class, 'privacyPublic'])->name('privacy.public');

// Account & data deletion instructions — public, no auth (required by Play Store account-deletion policy)
Route::get('/account-deletion', fn () => inertia('AccountDeletion/Public'))->name('account-deletion.public');

Route::get('/verify/hr-document/{token}', [\App\Http\Controllers\HR\HrDocumentVerificationController::class, 'show'])
    ->name('hr.document-requests.verify');

// Digital calling card — public, no auth
Route::get('/card/junlou', fn () => inertia('PublicCard'))->name('public.card');

// ── Office QR Client Satisfaction Survey — public, no auth, anonymous ────────
Route::get('/csm/survey/{token}', [\App\Http\Controllers\OfficeQrSurveyController::class, 'show'])
    ->middleware('throttle:60,1')
    ->name('csm.survey.show');
Route::post('/csm/survey/{token}', [\App\Http\Controllers\OfficeQrSurveyController::class, 'store'])
    ->middleware('throttle:10,1')
    ->name('csm.survey.store');

// ── Outgoing correspondences (SWR-2026-0030) — parent/guardian secure link, public, no auth ──
Route::prefix('/letter/{token}')->where(['token' => '[A-Za-z0-9]{48}'])->group(function () {
    Route::get('/',            [\App\Http\Controllers\CorrespondencePublicController::class, 'show'])->middleware('throttle:60,1')->name('correspondence.public.show');
    Route::post('/verify',     [\App\Http\Controllers\CorrespondencePublicController::class, 'verify'])->middleware('throttle:10,1')->name('correspondence.public.verify');
    Route::get('/file',        [\App\Http\Controllers\CorrespondencePublicController::class, 'file'])->middleware('throttle:30,1')->name('correspondence.public.file');
    Route::post('/acknowledge', [\App\Http\Controllers\CorrespondencePublicController::class, 'acknowledge'])->middleware('throttle:10,1')->name('correspondence.public.acknowledge');
});

// ── ALP anecdotal report (SWR-2026-0067) — parent/guardian secure link, public, no auth ──
Route::prefix('/alp-report/{token}')->where(['token' => '[A-Za-z0-9]{48}'])->group(function () {
    Route::get('/',        [\App\Http\Controllers\ALP\AlpAnecdotalParentController::class, 'show'])->middleware('throttle:60,1')->name('alp.anecdotal.parent.show');
    Route::post('/verify', [\App\Http\Controllers\ALP\AlpAnecdotalParentController::class, 'verify'])->middleware('throttle:10,1')->name('alp.anecdotal.parent.verify');
    Route::post('/sign',   [\App\Http\Controllers\ALP\AlpAnecdotalParentController::class, 'sign'])->middleware('throttle:10,1')->name('alp.anecdotal.parent.sign');
});

// ── GAD Data Dashboard — public, no auth ─────────────────────────────────────
Route::get('/gad-data', [\App\Http\Controllers\GadDataController::class, 'index'])
    ->name('gad-data');

// ── Self-service Enrollment Application — public, no auth ────────────────────
Route::get('/enroll', [\App\Http\Controllers\Registrar\EnrollmentApplicationController::class, 'create'])
    ->name('enrollment-application.create');
Route::post('/enroll', [\App\Http\Controllers\Registrar\EnrollmentApplicationController::class, 'store'])
    ->middleware('throttle:10,60') // public PII form: 10 submissions per IP per hour
    ->name('enrollment-application.store');
Route::get('/enroll/success/{referenceNo}', [\App\Http\Controllers\Registrar\EnrollmentApplicationController::class, 'success'])
    ->name('enrollment-application.success')
    ->where('referenceNo', 'ENR-[0-9]{4}-[0-9]+');

    // Library borrowing records name the borrowers (mostly students): signed-in library staff only.
    Route::middleware(['auth', 'pshs.email'])->group(function () {
        // Library Borrowings
        Route::get('/library/borrowings', [\App\Http\Controllers\LibraryBorrowingsController::class, 'index'])
            ->name('library.borrowings.index');
        Route::post('/library/borrowings', [\App\Http\Controllers\LibraryBorrowingsController::class, 'store'])
            ->name('library.borrowings.store');
        Route::post('/library/borrowings/{id}/return', [\App\Http\Controllers\LibraryBorrowingsController::class, 'processReturn'])
            ->name('library.borrowings.return');
        Route::post('/library/borrowings/{id}/override', [\App\Http\Controllers\LibraryBorrowingsController::class, 'overrideDueDate'])
            ->name('library.borrowings.override');

        Route::get('/library/collections/{id}/history', [\App\Http\Controllers\LibraryBorrowingsController::class, 'collectionHistory'])->name('library.collections.history');
        Route::get('/library/borrowers/{type}/{id}/history', [\App\Http\Controllers\LibraryBorrowingsController::class, 'borrowerHistory'])->name('library.borrowers.history');
    });

    // Library Collections
    Route::get('/library/collections/{id}', [\App\Http\Controllers\LibraryCollectionsController::class, 'show'])->where('id', '[0-9]+')->name('library.collections.show');

// ── System health check (auth required — internal monitoring only) ────────────
Route::get('/_status', [\App\Http\Controllers\HealthController::class, 'check'])
    ->middleware(['auth', 'throttle:30,1'])
    ->name('system.health');

// ── Public status page lives on its own domain so it survives outages of this one ──
Route::get('/status', fn () => redirect()->away(config('services.status.public_url')))->name('status.public');

// ── Public status page: admin side (incidents, maintenance) ───────────────────
Route::middleware(['auth'])->prefix('admin/status')->name('admin.status.')->group(function () {
    $c = \App\Http\Controllers\Admin\StatusAdminController::class;
    Route::get('/', [$c, 'index'])->middleware('permission:status.view|status.manage')->name('index');
    Route::middleware('permission:status.manage')->group(function () use ($c) {
        Route::post('/incidents', [$c, 'storeIncident'])->name('incidents.store');
        Route::patch('/incidents/{incident}', [$c, 'updateIncident'])->name('incidents.update')->whereNumber('incident');
        Route::post('/incidents/{incident}/updates', [$c, 'storeIncidentUpdate'])->name('incidents.updates.store')->whereNumber('incident');
        Route::post('/maintenances', [$c, 'storeMaintenance'])->name('maintenances.store');
        Route::delete('/maintenances/{maintenance}', [$c, 'destroyMaintenance'])->name('maintenances.destroy')->whereNumber('maintenance');
    });
});

// Office QR survey — read-only view/print, also accessible to CSM Feedback viewers (Evaluation Committee)
Route::middleware(['auth','permission:roles.assign|csm.view'])->group(function(){
    Route::get('/data-management/offices/{office}/qr-survey/pdf', [App\Http\Controllers\OfficeController::class, 'qrSurveyPdf'])->name('offices.qr-survey.pdf');
    Route::get('/data-management/offices/{office}/qr-survey/preview', [App\Http\Controllers\OfficeController::class, 'qrSurveyPreview'])->name('offices.qr-survey.preview');
});

// Data Management - Offices
Route::middleware(['auth','permission:roles.assign'])->group(function(){
    Route::get('/data-management/offices', [App\Http\Controllers\OfficeController::class, 'index'])->name('offices.index');
    Route::post('/data-management/offices', [App\Http\Controllers\OfficeController::class, 'store'])->name('offices.store');
    Route::put('/data-management/offices/{office}', [App\Http\Controllers\OfficeController::class, 'update'])->name('offices.update');
    Route::delete('/data-management/offices/{office}', [App\Http\Controllers\OfficeController::class, 'destroy'])->name('offices.destroy');
    // Office QR survey — regenerate/toggle stay Administrator-only (destructive/state-changing)
    Route::post('/data-management/offices/{office}/qr-survey/regenerate', [App\Http\Controllers\OfficeController::class, 'regenerateQrSurveyToken'])->name('offices.qr-survey.regenerate');
    Route::put('/data-management/offices/{office}/qr-survey/toggle', [App\Http\Controllers\OfficeController::class, 'toggleQrSurvey'])->name('offices.qr-survey.toggle');
    // Buildings
    Route::get('/data-management/buildings', [App\Http\Controllers\BuildingController::class, 'index'])->name('buildings.index');
    Route::post('/data-management/buildings', [App\Http\Controllers\BuildingController::class, 'store'])->name('buildings.store');
    Route::put('/data-management/buildings/{building}', [App\Http\Controllers\BuildingController::class, 'update'])->name('buildings.update');
    Route::delete('/data-management/buildings/{building}', [App\Http\Controllers\BuildingController::class, 'destroy'])->name('buildings.destroy');
    // Rooms
    Route::get('/data-management/rooms', [App\Http\Controllers\RoomController::class, 'index'])->name('rooms.index');
    Route::post('/data-management/rooms', [App\Http\Controllers\RoomController::class, 'store'])->name('rooms.store');
    Route::put('/data-management/rooms/{room}', [App\Http\Controllers\RoomController::class, 'update'])->name('rooms.update');
    Route::delete('/data-management/rooms/{room}', [App\Http\Controllers\RoomController::class, 'destroy'])->name('rooms.destroy');
    // Committees — retired 2026-09-10: this orphaned duplicate catalog CRUD
    // (no nav entry, no inbound links) is superseded by pm-committees.*
    // (App\Http\Controllers\PerformanceManagement\CommitteeAssignmentController).
    // Special Assignments
    Route::get('/data-management/special-assignments', [App\Http\Controllers\SpecialAssignmentController::class, 'index'])->name('special-assignments.index');
    Route::post('/data-management/special-assignments', [App\Http\Controllers\SpecialAssignmentController::class, 'store'])->name('special-assignments.store');
    Route::put('/data-management/special-assignments/{specialAssignment}', [App\Http\Controllers\SpecialAssignmentController::class, 'update'])->name('special-assignments.update');
    Route::delete('/data-management/special-assignments/{specialAssignment}', [App\Http\Controllers\SpecialAssignmentController::class, 'destroy'])->name('special-assignments.destroy');
    // Campuses
    Route::get('/data-management/campuses', [App\Http\Controllers\DataManagement\CampusController::class, 'index'])->name('campuses.index');
    Route::post('/data-management/campuses', [App\Http\Controllers\DataManagement\CampusController::class, 'store'])->name('campuses.store');
    Route::put('/data-management/campuses/{campus}', [App\Http\Controllers\DataManagement\CampusController::class, 'update'])->name('campuses.update');
    Route::delete('/data-management/campuses/{campus}', [App\Http\Controllers\DataManagement\CampusController::class, 'destroy'])->name('campuses.destroy');
    // Sections API (used by Rooms UI to load sections for a school year)
    Route::get('/sections', function (\Illuminate\Http\Request $request) {
        $q = \Illuminate\Support\Facades\DB::table('sections')->select('id', 'sectionname as name', 'syid');
        if ($request->has('syid')) {
            $q->where('syid', $request->query('syid'));
        }
        return response()->json($q->get());
    })->name('sections.index');
});


/*
|--------------------------------------------------------------------------
                        routeName: "library.statistics.report",
                        href: '#',
| Google login (server-side Socialite OAuth). The shared callback also serves
| the Student Portal via a session flag.
*/
Route::get('/auth/google', [GoogleAuthController::class, 'redirect'])->middleware('throttle:google-oauth')->name('auth.google');
Route::get('/auth/google/callback', [GoogleAuthController::class, 'callback'])->middleware('throttle:google-oauth')->name('auth.google.callback');

/*
|--------------------------------------------------------------------------
| Public Routes
|--------------------------------------------------------------------------
*/
Route::get('/', function () {
    return redirect()->route('login');
})->name('home');

Route::get('/hello', function () {
    return Inertia::render('Hello', [
        'message' => 'Welcome to Atlas!',
    ]);
})->name('hello');

// Library kiosk (public, no login required)
Route::get('/library/kiosk', [LibraryKioskController::class, 'index'])->name('library.kiosk');
Route::post('/library/kiosk/scan', [LibraryKioskController::class, 'scan'])
    ->middleware('throttle:30,1')
    ->name('library.kiosk.scan');
Route::post('/library/kiosk/sync', [LibraryKioskController::class, 'sync'])
    ->middleware('throttle:30,1')
    ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class])
    ->name('library.kiosk.sync');
Route::get('/library/kiosk-sw.js', [LibraryKioskController::class, 'serviceWorker'])->name('library.kiosk.sw');

// Public library collections kiosk (search collections without login)
Route::get('/library/collections/kiosk', [App\Http\Controllers\LibraryCollectionsController::class, 'kiosk'])->name('library.collections.kiosk');
Route::get('/library/collections/kiosk/search', [App\Http\Controllers\LibraryCollectionsController::class, 'publicSearch'])
    ->middleware('throttle:60,1')
    ->name('library.collections.kiosk.search');

// Clinic kiosk (public, no login required)
Route::get('/clinic/kiosk', [\App\Http\Controllers\ClinicKioskController::class, 'index'])->name('clinic.kiosk');
Route::post('/clinic/kiosk', [\App\Http\Controllers\ClinicKioskController::class, 'store'])
    ->middleware('throttle:20,1')
    ->name('clinic.kiosk.store');

// Guidance kiosk (public, no login required)
Route::get('/guidance/kiosk', [\App\Http\Controllers\GuidanceKioskController::class, 'index'])->name('guidance.kiosk');
Route::post('/guidance/kiosk', [\App\Http\Controllers\GuidanceKioskController::class, 'store'])
    ->middleware('throttle:20,1')
    ->name('guidance.kiosk.store');


    // Consultation log printable report (A4 landscape)
    Route::get('/consultations/log/print', [\App\Http\Controllers\ConsultationController::class, 'logPrint'])
        ->name('consultations.log.print')
        ->middleware('permission:health.view');
    // Employee consultation log route (uses same controller method)
    Route::get('/consultations/log/print/employee', [\App\Http\Controllers\ConsultationController::class, 'logPrint'])
        ->name('consultations.employee.log.print')
        ->middleware('permission:health.view');

/*
|--------------------------------------------------------------------------
| Authenticated Routes (PSHS email only)
|--------------------------------------------------------------------------
*/
Route::prefix('it-job-requests')->group(function () {

    // GET — For Approval (Division Chief view)
    Route::get('/for-approval', [ITJobRequestController::class, 'forApproval'])
        ->name('job-requests.for-approval')
        ->middleware(['auth', 'permission:it.requests.manage']);

    // GET — Signed link to approve request
    Route::get('dc/approve/{jobRequest}/{chief}', [\App\Http\Controllers\EmailApprovalLinkController::class, 'open'])
        ->name('it-job-requests.dc.approve')
        ->middleware('signed');

    // GET — Signed link to show decline form
    Route::get('dc/decline/{jobRequest}/{chief}', [ITJobRequestController::class, 'showDivisionChiefDeclineForm'])
        ->name('it-job-requests.dc.decline')
        ->middleware(['auth', 'pshs.email', 'signed', 'link-recipient']);

    Route::post('dc/decline/{jobRequest}/{chief}', [ITJobRequestController::class, 'submitDivisionChiefDecline'])
        ->name('it-job-requests.dc.decline.submit')
        ->middleware(['auth', 'pshs.email', 'signed', 'link-recipient']);


    // OCD signed routes
    Route::get('ocd/approve/{jobRequest}/{ocd}', [\App\Http\Controllers\EmailApprovalLinkController::class, 'open'])
        ->name('it-job-requests.ocd.approve')
        ->middleware('signed');


    // OCD Approval Decline
    Route::get('it-job-requests/ocd/decline/{jobRequest}/{ocd}', [ITJobRequestController::class, 'showOCDDeclineForm'])
        ->name('it-job-requests.ocd.decline')
        ->middleware(['auth', 'pshs.email', 'signed', 'link-recipient']);

    Route::post('it-job-requests/ocd/decline/{jobRequest}/{ocd}', [ITJobRequestController::class, 'submitOCDDecline'])
        ->name('it-job-requests.ocd.decline.submit')
        ->middleware(['auth', 'pshs.email', 'signed', 'link-recipient']);


});

// ── Holiday break greeting (System Settings > Holiday break) ──────────────────
Route::middleware('auth')->group(function () {
    Route::get('/holiday-break', [\App\Http\Controllers\HolidayBreakController::class, 'show'])->name('holiday.show');
    Route::post('/holiday-break/continue', [\App\Http\Controllers\HolidayBreakController::class, 'continue'])->name('holiday.continue');
});

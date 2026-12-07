<?php

use App\Http\Controllers\ResidenceHall\RhApplicationController;
use App\Http\Controllers\ResidenceHall\RhClinicReferralController;
use App\Http\Controllers\ResidenceHall\RhApplianceController;
use App\Http\Controllers\ResidenceHall\RhDashboardController;
use App\Http\Controllers\ResidenceHall\RhFeeController;
use App\Http\Controllers\ResidenceHall\RhHousekeepingController;
use App\Http\Controllers\ResidenceHall\RhIncidentController;
use App\Http\Controllers\ResidenceHall\RhNightlyMonitoringController;
use App\Http\Controllers\ResidenceHall\RhInternController;
use App\Http\Controllers\ResidenceHall\RhLeavePassController;
use App\Http\Controllers\ResidenceHall\RhRoomController;
use App\Http\Controllers\ResidenceHall\RhWaiverController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Residence Hall (RHU) Routes
|--------------------------------------------------------------------------
|
| Permission scopes:
|   rh.dashboard.view          — view dashboard
|   rh.rooms.manage            — manage room catalog
|   rh.applications.view       — view applications
|   rh.applications.evaluate   — evaluate / recommend (RH Committee)
|   rh.applications.approve    — approve / reject (Campus Director)
|   rh.interns.view            — view intern roster
|   rh.interns.manage          — room assignment, check-in/out, contract
|   rh.leave-passes.view       — view leave pass queue
|   rh.leave-passes.approve    — approve / reject leave passes
|   rh.leave-passes.guard      — guard departure / return logging
|   rh.housekeeping.*          — submit / view / review (SSD Chief) / export / manage (SWR-2026-0057)
|   rh.incidents.manage        — log and resolve incidents
|   rh.fees.manage             — fee ledger and payment recording
|   rh.reports.view            — monthly reports
|   rh.clinic-referrals.*      — submit / view-own / view-all / acknowledge / concur / export / manage (SWR-2026-0017)
|   rh.nightly.*               — submit / view / correct / review / export (SWR-2026-0016)
|
*/

Route::middleware(['web', 'auth', 'verified'])
    ->prefix('rh')
    ->name('rh.')
    ->group(function () {

        // ── Dashboard ─────────────────────────────────────────────────────────
        Route::middleware('permission:rh.dashboard.view')
            ->get('/dashboard', [RhDashboardController::class, 'index'])
            ->name('dashboard');

        // ── Rooms ─────────────────────────────────────────────────────────────
        Route::middleware('permission:rh.rooms.manage')->group(function () {
            Route::get('/rooms', [RhRoomController::class, 'index'])->name('rooms.index');
            Route::get('/rooms/{rhRoom}', [RhRoomController::class, 'show'])->name('rooms.show');
            Route::post('/rooms', [RhRoomController::class, 'store'])->name('rooms.store');
            Route::put('/rooms/{rhRoom}', [RhRoomController::class, 'update'])->name('rooms.update');
            Route::delete('/rooms/{rhRoom}', [RhRoomController::class, 'destroy'])->name('rooms.destroy');
            Route::post('/rooms/{rhRoom}/assign-bed', [RhRoomController::class, 'assignBed'])->name('rooms.assign-bed');
            Route::post('/rooms/{rhRoom}/unassign-bed', [RhRoomController::class, 'unassignBed'])->name('rooms.unassign-bed');
        });

        // ── Applications ──────────────────────────────────────────────────────
        Route::middleware('permission:rh.applications.view|rh.applications.evaluate|rh.applications.approve')
            ->get('/applications', [RhApplicationController::class, 'index'])
            ->name('applications.index');

        Route::middleware('permission:rh.applications.view|rh.applications.evaluate|rh.applications.approve')
            ->get('/applications/{rhApplication}', [RhApplicationController::class, 'show'])
            ->name('applications.show');

        Route::middleware('permission:rh.applications.evaluate')->group(function () {
            Route::post('/applications', [RhApplicationController::class, 'store'])->name('applications.store');
            Route::post('/applications/{rhApplication}/evaluate', [RhApplicationController::class, 'evaluate'])->name('applications.evaluate');
        });

        Route::middleware('permission:rh.applications.approve')
            ->post('/applications/{rhApplication}/approve', [RhApplicationController::class, 'approve'])
            ->name('applications.approve');

        // ── Interns ───────────────────────────────────────────────────────────
        Route::middleware('permission:rh.interns.view|rh.interns.manage')
            ->get('/interns', [RhInternController::class, 'index'])
            ->name('interns.index');

        Route::middleware('permission:rh.interns.view|rh.interns.manage')
            ->get('/interns/{rhIntern}', [RhInternController::class, 'show'])
            ->name('interns.show');

        Route::middleware('permission:rh.interns.manage')->group(function () {
            Route::post('/interns', [RhInternController::class, 'store'])->name('interns.store');
            Route::put('/interns/{rhIntern}', [RhInternController::class, 'update'])->name('interns.update');
            Route::post('/interns/{rhIntern}/check-out', [RhInternController::class, 'checkOut'])->name('interns.check-out');
        });

        // ── Waiver (per intern) ───────────────────────────────────────────────
        Route::middleware('permission:rh.interns.manage')
            ->post('/interns/{rhIntern}/waiver', [RhWaiverController::class, 'save'])
            ->name('interns.waiver.save');

        // ── Appliances (per intern) ───────────────────────────────────────────
        Route::middleware('permission:rh.interns.manage')->group(function () {
            Route::post('/interns/{rhIntern}/appliances', [RhApplianceController::class, 'store'])->name('appliances.store');
            Route::put('/appliances/{rhAppliance}', [RhApplianceController::class, 'update'])->name('appliances.update');
            Route::delete('/appliances/{rhAppliance}', [RhApplianceController::class, 'destroy'])->name('appliances.destroy');
            Route::post('/appliances/{rhAppliance}/approve', [RhApplianceController::class, 'approve'])->name('appliances.approve');
        });

        // ── Leave Passes ──────────────────────────────────────────────────────
        Route::middleware('permission:rh.leave-passes.view|rh.leave-passes.approve|rh.leave-passes.guard')
            ->get('/leave-passes', [RhLeavePassController::class, 'index'])
            ->name('leave-passes.index');

        Route::middleware('permission:rh.leave-passes.view|rh.leave-passes.approve')
            ->post('/leave-passes', [RhLeavePassController::class, 'store'])
            ->name('leave-passes.store');

        Route::middleware('permission:rh.leave-passes.approve')
            ->post('/leave-passes/{rhLeavePass}/approve', [RhLeavePassController::class, 'approve'])
            ->name('leave-passes.approve');

        Route::middleware('permission:rh.leave-passes.guard')->group(function () {
            Route::post('/leave-passes/{rhLeavePass}/depart', [RhLeavePassController::class, 'depart'])->name('leave-passes.depart');
            Route::post('/leave-passes/{rhLeavePass}/return', [RhLeavePassController::class, 'returnIn'])->name('leave-passes.return');
        });

        // ── Good Housekeeping Checklist (SWR-2026-0057, PSHS-00-F-RHU-05) ─────
        $hkAny = 'permission:rh.housekeeping.manage|rh.housekeeping.submit|rh.housekeeping.view|rh.housekeeping.review|rh.housekeeping.export';
        Route::middleware($hkAny)->group(function () {
            Route::get('/housekeeping', [RhHousekeepingController::class, 'index'])->name('housekeeping.index');
            Route::get('/housekeeping/weekly', [RhHousekeepingController::class, 'weekly'])->name('housekeeping.weekly');
            Route::get('/housekeeping/weekly/pdf', [RhHousekeepingController::class, 'pdf'])->name('housekeeping.pdf');
        });
        Route::middleware('permission:rh.housekeeping.manage|rh.housekeeping.submit')->group(function () {
            Route::post('/housekeeping', [RhHousekeepingController::class, 'store'])->middleware('throttle:120,1')->name('housekeeping.store');
            Route::post('/housekeeping/submit', [RhHousekeepingController::class, 'submit'])->middleware('throttle:20,1')->name('housekeeping.submit');
        });
        Route::middleware('permission:rh.housekeeping.review')->group(function () {
            Route::get('/housekeeping/review', [RhHousekeepingController::class, 'review'])->name('housekeeping.review');
            Route::post('/housekeeping/batches/{batchId}/conform', [RhHousekeepingController::class, 'conform'])->whereNumber('batchId')->middleware('throttle:20,1')->name('housekeeping.conform');
            Route::post('/housekeeping/batches/{batchId}/return', [RhHousekeepingController::class, 'returnRooms'])->whereNumber('batchId')->name('housekeeping.return');
        });
        Route::middleware('permission:rh.housekeeping.manage')
            ->post('/housekeeping/{rhHousekeepingCheck}/conforme', [RhHousekeepingController::class, 'conforme'])->name('housekeeping.conforme');

        // ── Incidents ─────────────────────────────────────────────────────────
        Route::middleware('permission:rh.incidents.manage')->group(function () {
            Route::get('/incidents', [RhIncidentController::class, 'index'])->name('incidents.index');
            Route::post('/incidents', [RhIncidentController::class, 'store'])->name('incidents.store');
            Route::put('/incidents/{rhIncident}', [RhIncidentController::class, 'update'])->name('incidents.update');
            Route::post('/incidents/{rhIncident}/resolve', [RhIncidentController::class, 'resolve'])->name('incidents.resolve');
        });

        // ── Fee Ledger ────────────────────────────────────────────────────────
        Route::middleware('permission:rh.fees.manage')->group(function () {
            Route::get('/fees', [RhFeeController::class, 'index'])->name('fees.index');
            Route::post('/fees/generate', [RhFeeController::class, 'generate'])->name('fees.generate');
            Route::post('/fees/{rhFeeLedger}/mark-paid', [RhFeeController::class, 'markPaid'])->name('fees.mark-paid');
        });

        // ── Dormers Clinic Referral (SWR-2026-0017) ───────────────────────────
        // Health data: row-level access is enforced by RhClinicReferral::visibleTo(); the permission
        // middleware only decides who may open the module at all.
        Route::prefix('clinic-referrals')->name('clinic-referrals.')->group(function () {
            $any = 'permission:rh.clinic-referrals.submit|rh.clinic-referrals.view-own|rh.clinic-referrals.view-all'
                 . '|rh.clinic-referrals.acknowledge|rh.clinic-referrals.concur';

            Route::middleware($any)->get('/', [RhClinicReferralController::class, 'index'])->name('index');

            Route::middleware('permission:rh.clinic-referrals.submit')->group(function () {
                Route::get('/create', [RhClinicReferralController::class, 'create'])->name('create');
                Route::get('/dormers', [RhClinicReferralController::class, 'dormers'])->middleware('throttle:60,1')->name('dormers');
                Route::post('/', [RhClinicReferralController::class, 'store'])->middleware('throttle:20,1')->name('store');
            });

            Route::middleware('permission:rh.clinic-referrals.export')->group(function () {
                Route::get('/register', [RhClinicReferralController::class, 'register'])->name('register');
                Route::get('/{id}/pdf', [RhClinicReferralController::class, 'pdf'])->whereNumber('id')->name('pdf');
            });

            Route::middleware('permission:rh.clinic-referrals.manage')->group(function () {
                Route::post('/referrers', [RhClinicReferralController::class, 'referrerStore'])->name('referrers.store');
                Route::put('/referrers/{referrer}', [RhClinicReferralController::class, 'referrerUpdate'])->name('referrers.update');
            });

            Route::middleware($any)->group(function () {
                Route::get('/{id}', [RhClinicReferralController::class, 'show'])->whereNumber('id')->name('show');
                Route::get('/{id}/photo/{index}', [RhClinicReferralController::class, 'photo'])
                    ->whereNumber('id')->whereNumber('index')->name('photo');
            });

            Route::middleware('permission:rh.clinic-referrals.submit|rh.clinic-referrals.view-all')->group(function () {
                Route::put('/{id}', [RhClinicReferralController::class, 'update'])->whereNumber('id')->name('update');
                Route::post('/{id}/addendum', [RhClinicReferralController::class, 'addendum'])->whereNumber('id')->name('addendum');
            });

            Route::middleware('permission:rh.clinic-referrals.acknowledge')
                ->post('/{id}/acknowledge', [RhClinicReferralController::class, 'acknowledge'])
                ->whereNumber('id')->name('acknowledge');

            Route::middleware('permission:rh.clinic-referrals.concur')
                ->post('/{id}/concur', [RhClinicReferralController::class, 'concur'])
                ->whereNumber('id')->name('concur');
        });

        // ── Dorm Nightly Monitoring (SWR-2026-0016) ───────────────────────────
        // Hall scoping (own `rh_hall`, or both) is enforced in NightlyMonitoringService; the permission
        // middleware only decides who may open the module at all.
        Route::prefix('nightly')->name('nightly.')->group(function () {
            $any = 'permission:rh.nightly.submit|rh.nightly.view|rh.nightly.correct|rh.nightly.review|rh.nightly.export';
            $date = '[0-9]{4}-[0-9]{2}-[0-9]{2}';
            $type = 'headcount|study_time|lights_off';

            Route::middleware($any)->group(function () use ($date) {
                Route::get('/', [RhNightlyMonitoringController::class, 'index'])->name('index');
                Route::get('/night/{date}/{hall}', [RhNightlyMonitoringController::class, 'show'])
                    ->where(['date' => $date, 'hall' => 'BRH|GRH'])->name('show');
                Route::get('/records/{id}/photo/{index}', [RhNightlyMonitoringController::class, 'photo'])
                    ->whereNumber('id')->whereNumber('index')->name('photo');
            });

            Route::middleware('permission:rh.nightly.submit')->group(function () use ($type) {
                Route::get('/form/{type}', [RhNightlyMonitoringController::class, 'create'])->where('type', $type)->name('create');
                Route::post('/form/{type}', [RhNightlyMonitoringController::class, 'store'])->where('type', $type)
                    ->middleware('throttle:20,1')->name('store');
            });

            Route::middleware('permission:rh.nightly.submit|rh.nightly.correct')->group(function () {
                Route::get('/records/{id}/edit', [RhNightlyMonitoringController::class, 'edit'])->whereNumber('id')->name('edit');
                Route::put('/records/{id}', [RhNightlyMonitoringController::class, 'update'])->whereNumber('id')
                    ->middleware('throttle:20,1')->name('update');
            });

            Route::middleware('permission:rh.nightly.submit|rh.nightly.correct|rh.nightly.review')
                ->post('/night/{date}/{hall}/addendum', [RhNightlyMonitoringController::class, 'addendum'])
                ->where(['date' => $date, 'hall' => 'BRH|GRH'])->name('addendum');

            Route::middleware('permission:rh.nightly.review')
                ->post('/night/{date}/{hall}/confirm', [RhNightlyMonitoringController::class, 'confirm'])
                ->where(['date' => $date, 'hall' => 'BRH|GRH'])->name('confirm');

            Route::middleware('permission:rh.nightly.export')->group(function () use ($date) {
                Route::get('/register', [RhNightlyMonitoringController::class, 'register'])->name('register');
                Route::get('/night/{date}/{hall}/pdf', [RhNightlyMonitoringController::class, 'pdf'])
                    ->where(['date' => $date, 'hall' => 'BRH|GRH'])->name('pdf');
            });
        });

        // ── Student search (shared across RH controllers) ─────────────────────
        Route::middleware('permission:rh.applications.evaluate|rh.interns.manage')
            ->get('/students/search', function (\Illuminate\Http\Request $request) {
                $resolver = app(\App\Services\Discipline\StudentResolver::class);
                return response()->json($resolver->search($request->query('q', '')));
            })->name('students.search');
    });

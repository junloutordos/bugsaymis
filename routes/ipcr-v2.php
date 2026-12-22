<?php

use App\Http\Controllers\IPCRV2\EmployeeIpcrV2Controller;
use Illuminate\Support\Facades\Route;

Route::middleware(['web', 'auth', 'pshs.email', \App\Http\Middleware\RemembersStudentEvaluations::class])->group(function () {
    Route::middleware('permission:ipcr.v2.view')->group(function () {
        Route::get('/employee-ipcr-v2', [EmployeeIpcrV2Controller::class, 'index'])->name('employee-ipcr-v2.index');
        Route::get('/employee-ipcr-v2/{id}', [EmployeeIpcrV2Controller::class, 'show'])->name('employee-ipcr-v2.show');
        Route::get('/ipcr-v2/{id}/pdf', [\App\Http\Controllers\IPCRV2\IpcrV2PdfController::class, 'show'])->name('ipcr-v2-pdf.show');
    });

    // The approver's plan picker for a function request; canDecide() is the real guard.
    Route::get('/function-requests/{functionRequest}/plans', [\App\Http\Controllers\IPCRV2\EmployeeFunctionRequestController::class, 'decisionPlans'])->name('function-requests.decision-plans');

    Route::middleware('permission:ipcr.v2.create')->group(function () {
        Route::post('/employee-ipcr-v2/generate-targets', [EmployeeIpcrV2Controller::class, 'generateTargets'])->name('employee-ipcr-v2.generateTargets');
        Route::post('/employee-ipcr-v2/{id}/sync-functions', [EmployeeIpcrV2Controller::class, 'syncFunctions'])->name('employee-ipcr-v2.syncFunctions');
        Route::get('/employee-ipcr-v2/{id}/function-request-plans', [\App\Http\Controllers\IPCRV2\EmployeeFunctionRequestController::class, 'plans'])->name('employee-ipcr-v2.function-request-plans');
        Route::post('/employee-ipcr-v2/{id}/function-requests', [\App\Http\Controllers\IPCRV2\EmployeeFunctionRequestController::class, 'store'])->name('employee-ipcr-v2.function-requests.store');
        Route::post('/employee-ipcr-v2/function-requests/{functionRequest}/withdraw', [\App\Http\Controllers\IPCRV2\EmployeeFunctionRequestController::class, 'withdraw'])->name('employee-ipcr-v2.function-requests.withdraw');
    });

    Route::middleware('permission:ipcr.v2.submit')->group(function () {
        Route::post('/employee-ipcr-v2/{id}/submit-review', [EmployeeIpcrV2Controller::class, 'submitForReview'])->name('employee-ipcr-v2.submitReview');
        Route::post('/employee-ipcr-v2/{id}/submit-rating', [EmployeeIpcrV2Controller::class, 'submitForRating'])->name('employee-ipcr-v2.submitRating');
        Route::delete('/employee-ipcr-v2/{id}', [EmployeeIpcrV2Controller::class, 'destroy'])->name('employee-ipcr-v2.destroy');
    });

    Route::middleware('permission:ipcr.v2.update')->group(function () {
        Route::post('/ipcr-v2/{id}/progress-reports', [\App\Http\Controllers\IPCRV2\ProgressReportController::class, 'store'])->name('ipcr-v2-progress.store')->whereNumber('id');
        Route::post('/ipcr-v2/milestones', [\App\Http\Controllers\IPCRV2\MilestoneController::class, 'store'])->name('ipcr-v2-milestones.store');
        Route::put('/ipcr-v2/milestones/{milestone}', [\App\Http\Controllers\IPCRV2\MilestoneController::class, 'update'])->name('ipcr-v2-milestones.update');
        Route::delete('/ipcr-v2/milestones/{milestone}', [\App\Http\Controllers\IPCRV2\MilestoneController::class, 'destroy'])->name('ipcr-v2-milestones.destroy');
        Route::put('/employee-ipcr-v2/{id}/core-items/{coreItem}', [EmployeeIpcrV2Controller::class, 'updateCoreItem'])->name('employee-ipcr-v2.updateCoreItem');
        Route::put('/employee-ipcr-v2/{id}/support-items/{supportItem}', [EmployeeIpcrV2Controller::class, 'updateSupportItem'])->name('employee-ipcr-v2.updateSupportItem');
    });

    // Progress monitoring — scoping (supervisor / unit head / Division Chief / campus-wide) is enforced by IpcrV2MonitoringService.
    Route::middleware('permission:ipcr.v2.view')->group(function () {
        Route::get('/performance-management/progress-monitoring', [\App\Http\Controllers\IPCRV2\MonitoringController::class, 'index'])->name('ipcr-v2-monitoring.index');
        Route::get('/performance-management/progress-monitoring/report', [\App\Http\Controllers\IPCRV2\MonitoringController::class, 'report'])->name('ipcr-v2-monitoring.report');
        Route::get('/performance-management/progress-monitoring/{id}', [\App\Http\Controllers\IPCRV2\MonitoringController::class, 'show'])->name('ipcr-v2-monitoring.show')->whereNumber('id');
        Route::post('/performance-management/progress-monitoring/{id}/observations', [\App\Http\Controllers\IPCRV2\ObservationController::class, 'store'])->name('ipcr-v2-observations.store')->whereNumber('id');
        Route::put('/performance-management/progress-monitoring/observations/{observation}', [\App\Http\Controllers\IPCRV2\ObservationController::class, 'update'])->name('ipcr-v2-observations.update');
        Route::delete('/performance-management/progress-monitoring/observations/{observation}', [\App\Http\Controllers\IPCRV2\ObservationController::class, 'destroy'])->name('ipcr-v2-observations.destroy');
        Route::post('/performance-management/progress-monitoring/{ipcrV2}/coaching-sessions', [\App\Http\Controllers\IPCRV2\IpcrV2CoachingSessionController::class, 'store'])->name('ipcr-v2-monitoring.coaching.store')->whereNumber('ipcrV2');
        Route::delete('/performance-management/progress-monitoring/{ipcrV2}/coaching-sessions/{coachingSession}', [\App\Http\Controllers\IPCRV2\IpcrV2CoachingSessionController::class, 'destroy'])->name('ipcr-v2-monitoring.coaching.destroy')->whereNumber('ipcrV2');
        Route::post('/performance-management/progress-monitoring/reports/{report}/review', [\App\Http\Controllers\IPCRV2\ProgressReportController::class, 'review'])->name('ipcr-v2-progress.review');
    });

    Route::middleware('permission:ipcr.v2.view')->group(function () {
        Route::get('/performance-management/my-unit-v2', [\App\Http\Controllers\IPCRV2\MyUnitIpcrV2Controller::class, 'index'])->name('my-unit-ipcr-v2.index');
        Route::get('/performance-management/my-unit-v2/{id}', [\App\Http\Controllers\IPCRV2\MyUnitIpcrV2Controller::class, 'show'])->name('my-unit-ipcr-v2.show');
    });

    Route::middleware('permission:ipcr.v2.approve')->group(function () {
        Route::get('/division-chief/ipcr-v2', [\App\Http\Controllers\IPCRV2\DivisionChiefIpcrV2Controller::class, 'index'])->name('division-chief-ipcr-v2.index');
        Route::get('/division-chief/ipcr-v2/{id}', [\App\Http\Controllers\IPCRV2\DivisionChiefIpcrV2Controller::class, 'show'])->name('division-chief-ipcr-v2.show');
        Route::post('/division-chief/ipcr-v2/{id}/approve-targets', [\App\Http\Controllers\IPCRV2\DivisionChiefIpcrV2Controller::class, 'approveTargets'])->name('division-chief-ipcr-v2.approveTargets');
        Route::post('/division-chief/ipcr-v2/{id}/disapprove-targets', [\App\Http\Controllers\IPCRV2\DivisionChiefIpcrV2Controller::class, 'disapproveTargets'])->name('division-chief-ipcr-v2.disapproveTargets');
        Route::put('/division-chief/ipcr-v2/{id}/core-items/{coreItem}/rate', [\App\Http\Controllers\IPCRV2\DivisionChiefIpcrV2Controller::class, 'rateCoreItem'])->name('division-chief-ipcr-v2.rateCoreItem');
        Route::put('/division-chief/ipcr-v2/{id}/support-items/{supportItem}/rate', [\App\Http\Controllers\IPCRV2\DivisionChiefIpcrV2Controller::class, 'rateSupportItem'])->name('division-chief-ipcr-v2.rateSupportItem');
        Route::post('/division-chief/ipcr-v2/{id}/reopen-after-pmt-return', [\App\Http\Controllers\IPCRV2\DivisionChiefIpcrV2Controller::class, 'reopenAfterPmtReturn'])->name('division-chief-ipcr-v2.reopenAfterPmtReturn');
        Route::post('/division-chief/ipcr-v2/{id}/submit-to-pmt', [\App\Http\Controllers\IPCRV2\DivisionChiefIpcrV2Controller::class, 'submitToPMT'])->name('division-chief-ipcr-v2.submitToPMT');
        Route::put('/division-chief/ipcr-v2/{id}/comments', [\App\Http\Controllers\IPCRV2\DivisionChiefIpcrV2Controller::class, 'updateComments'])->name('division-chief-ipcr-v2.updateComments');

        Route::post('/division-chief/ipcr-v2/{ipcrV2}/coaching-sessions', [\App\Http\Controllers\IPCRV2\IpcrV2CoachingSessionController::class, 'store'])->name('ipcr-v2-coaching-sessions.store');
        Route::delete('/division-chief/ipcr-v2/{ipcrV2}/coaching-sessions/{coachingSession}', [\App\Http\Controllers\IPCRV2\IpcrV2CoachingSessionController::class, 'destroy'])->name('ipcr-v2-coaching-sessions.destroy');

        Route::get('/pmt/ipcr-v2', [\App\Http\Controllers\IPCRV2\PMTIpcrV2Controller::class, 'index'])->name('pmt-ipcr-v2.index');
        Route::get('/pmt/ipcr-v2/{id}', [\App\Http\Controllers\IPCRV2\PMTIpcrV2Controller::class, 'show'])->name('pmt-ipcr-v2.show');
        Route::post('/pmt/ipcr-v2/{id}/approve', [\App\Http\Controllers\IPCRV2\PMTIpcrV2Controller::class, 'approve'])->name('pmt-ipcr-v2.approve');
        Route::post('/pmt/ipcr-v2/{id}/return', [\App\Http\Controllers\IPCRV2\PMTIpcrV2Controller::class, 'returnForRevision'])->name('pmt-ipcr-v2.return');
        Route::post('/pmt/ipcr-v2/{id}/director-sign', [\App\Http\Controllers\IPCRV2\PMTIpcrV2Controller::class, 'directorSign'])->name('pmt-ipcr-v2.directorSign');
    });

    Route::middleware('permission:ipcr.v2.monitor')->group(function () {
        Route::get('/hr/ipcr-v2', [\App\Http\Controllers\IPCRV2\HRIpcrV2Controller::class, 'index'])->name('hr-ipcr-v2.index');
        Route::get('/hr/ipcr-v2/{id}', [\App\Http\Controllers\IPCRV2\HRIpcrV2Controller::class, 'show'])->name('hr-ipcr-v2.show');
        Route::post('/hr/ipcr-v2/{id}/submit-to-pmt', [\App\Http\Controllers\IPCRV2\HRIpcrV2Controller::class, 'submitToPMT'])->name('hr-ipcr-v2.submitToPMT');
        Route::post('/hr/ipcr-v2/batch-submit-to-pmt', [\App\Http\Controllers\IPCRV2\HRIpcrV2Controller::class, 'batchSubmitToPMT'])->name('hr-ipcr-v2.batchSubmitToPMT');
    });

    Route::middleware('permission:ipcr.v2.view')->get('/ipcr-v2/rating', [\App\Http\Controllers\IPCRV2\RowRatingController::class, 'index'])->name('ipcr-v2.rating.index');

    Route::middleware('permission:ipcr.v2.view')->post('/ipcr-v2/rating/{record}/send-back', [\App\Http\Controllers\IPCRV2\RowRatingController::class, 'sendBack'])->whereNumber('record')->name('ipcr-v2.rating.send-back');

    Route::middleware('permission:ipcr.v2.view')->get('/ipcr-v2/rating/progress', [\App\Http\Controllers\IPCRV2\RowRatingController::class, 'progress'])->name('ipcr-v2.rating.progress');

    // Row raters: any employee may be one, so each action checks the row itself.
    Route::middleware('permission:ipcr.v2.view')->prefix('ipcr-v2/rating/rows/{type}/{item}')->whereIn('type', ['core', 'support'])->whereNumber('item')->group(function () {
        $rating = \App\Http\Controllers\IPCRV2\RowRatingController::class;
        Route::put('/', [$rating, 'rate'])->name('ipcr-v2.rating.rate');
        Route::post('/na', [$rating, 'requestNa'])->name('ipcr-v2.rating.na');
        Route::delete('/na', [$rating, 'withdrawNa'])->name('ipcr-v2.rating.na.withdraw');
        Route::post('/na/confirm', [$rating, 'confirmNa'])->name('ipcr-v2.rating.na.confirm');
        Route::get('/raters', [$rating, 'raters'])->name('ipcr-v2.rating.raters');
        Route::post('/reassign', [$rating, 'reassign'])->name('ipcr-v2.rating.reassign');
        Route::post('/remind', [$rating, 'remind'])->name('ipcr-v2.rating.remind');
    });

    Route::middleware('permission:ipcr.v2.rating-chain.manage')->group(function () {
        $chain = \App\Http\Controllers\IPCRV2\RatingChainController::class;
        Route::get('/ipcr-v2/rating-chain', [$chain, 'index'])->name('ipcr-v2.rating-chain.index');
        Route::get('/ipcr-v2/rating-chain/check/{user}', [$chain, 'check'])->name('ipcr-v2.rating-chain.check');
        Route::put('/ipcr-v2/rating-chain/settings', [$chain, 'saveSettings'])->name('ipcr-v2.rating-chain.settings');
        Route::post('/ipcr-v2/rating-chain/rules', [$chain, 'saveRule'])->name('ipcr-v2.rating-chain.rules.save');
        Route::delete('/ipcr-v2/rating-chain/rules/{rule}', [$chain, 'destroyRule'])->name('ipcr-v2.rating-chain.rules.destroy');
        Route::post('/ipcr-v2/rating-chain/map-legacy', [$chain, 'mapLegacy'])->name('ipcr-v2.rating-chain.map-legacy');
    });

    Route::middleware('role:Administrator')->group(function () {
        Route::get('/admin/ipcr-v2', [\App\Http\Controllers\IPCRV2\AdminIpcrV2Controller::class, 'index'])->name('admin-ipcr-v2.index');
        Route::get('/admin/ipcr-v2/{id}', [\App\Http\Controllers\IPCRV2\AdminIpcrV2Controller::class, 'show'])->name('admin-ipcr-v2.show');
        Route::post('/admin/ipcr-v2/{id}/reopen', [\App\Http\Controllers\IPCRV2\AdminIpcrV2Controller::class, 'reopen'])->name('admin-ipcr-v2.reopen');
    });
});

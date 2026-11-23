<?php

use App\Http\Controllers\SCM\AdjustmentController;
use App\Http\Controllers\SCM\CharacterRatingController;
use App\Http\Controllers\SCM\ExportController;
use App\Http\Controllers\SCM\FormInterventionController;
use App\Http\Controllers\SCM\NarrativeController;
use App\Http\Controllers\SCM\PacketController;
use App\Http\Controllers\SCM\SettingsController;
use App\Http\Controllers\SCM\SummaryReportController;
use App\Services\SCM\ScmDocuments;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| SCM Documents Module Routes
|--------------------------------------------------------------------------
| Permissions: scm.packet.view|view-all|edit|submit|check|lock|unlock, scm.character.edit,
| scm.config.manage, scm.guidance.context. Section scope is enforced in ScmAccess.
*/

Route::middleware(['auth'])->prefix('scm')->name('scm.')->group(function () {
    Route::middleware('permission:scm.config.manage')->prefix('settings')->name('settings.')->group(function () {
        Route::get('/', [SettingsController::class, 'index'])->name('index');
        Route::post('/groups', [SettingsController::class, 'storeGroup'])->name('groups.store');
        Route::post('/groups/sync', [SettingsController::class, 'syncGroups'])->name('groups.sync');
        Route::post('/groups/copy-forward', [SettingsController::class, 'copyForward'])->name('groups.copy-forward');
        Route::put('/groups/{group}', [SettingsController::class, 'updateGroup'])->name('groups.update');
        Route::delete('/groups/{group}', [SettingsController::class, 'destroyGroup'])->name('groups.destroy');
        Route::put('/rules', [SettingsController::class, 'updateRules'])->name('rules.update');
        Route::put('/signatories', [SettingsController::class, 'updateSignatories'])->name('signatories.update');
    });

    Route::middleware('permission:scm.packet.view|scm.packet.view-all')->group(function () {
        Route::get('/', [\App\Http\Controllers\SCM\CommandCenterController::class, 'index'])->name('index');
        Route::post('/packets', [\App\Http\Controllers\SCM\PacketController::class, 'store'])->name('packets.store');
        Route::get('/summary-report', [SummaryReportController::class, 'index'])->name('summary-report.index');
        Route::get('/summary-report/pdf', [SummaryReportController::class, 'pdf'])->name('summary-report.pdf');
        Route::get('/summary-report/xlsx', [SummaryReportController::class, 'xlsx'])->name('summary-report.xlsx');
        Route::get('/packets/{packet}', [\App\Http\Controllers\SCM\PacketController::class, 'show'])->name('packets.show');
        Route::post('/packets/{packet}/submit', [\App\Http\Controllers\SCM\PacketController::class, 'submit'])->name('packets.submit');
        Route::post('/packets/{packet}/check', [\App\Http\Controllers\SCM\PacketController::class, 'check'])->name('packets.check');
        Route::post('/packets/{packet}/lock', [\App\Http\Controllers\SCM\PacketController::class, 'lock'])->name('packets.lock');
        Route::post('/packets/{packet}/release', [PacketController::class, 'release'])->name('packets.release');
        Route::post('/packets/{packet}/retract', [PacketController::class, 'retract'])->name('packets.retract');
        Route::post('/release-bulk', [PacketController::class, 'releaseBulk'])->name('release-bulk');
        Route::post('/packets/{packet}/unlock', [PacketController::class, 'unlock'])->name('packets.unlock');
        Route::post('/packets/{packet}/return', [PacketController::class, 'returnToDraft'])->name('packets.return');
        Route::get('/packets/{packet}/completeness', [PacketController::class, 'completeness'])->name('packets.completeness');
        Route::put('/packets/{packet}/adjustments/attendance', [AdjustmentController::class, 'attendance'])->name('packets.adjustments.attendance');
        Route::post('/packets/{packet}/adjustments/cases', [AdjustmentController::class, 'storeCase'])->name('packets.adjustments.cases.store');
        Route::put('/packets/{packet}/adjustments/cases/{manualCase}', [AdjustmentController::class, 'updateCase'])->name('packets.adjustments.cases.update');
        Route::delete('/packets/{packet}/adjustments/cases/{manualCase}', [AdjustmentController::class, 'destroyCase'])->name('packets.adjustments.cases.destroy');
        Route::put('/packets/{packet}/adjustments/profile', [AdjustmentController::class, 'profile'])->name('packets.adjustments.profile');
        Route::put('/packets/{packet}/adjustments/reasons', [AdjustmentController::class, 'reasons'])->name('packets.adjustments.reasons');
        Route::put('/packets/{packet}/character-ratings/overall', [CharacterRatingController::class, 'overall'])->name('packets.ratings.overall');
        Route::put('/packets/{packet}/character-ratings/cell', [CharacterRatingController::class, 'cell'])->name('packets.ratings.cell');
        Route::put('/packets/{packet}/character-ratings/trait', [CharacterRatingController::class, 'trait'])->name('packets.ratings.trait');
    });

    // Auth only: a subject teacher needs no SCM permission to sign (or read) the grading sheet they are asked to sign.
    // PacketController::sign and ExportController::viewModel enforce who may.
    Route::post('/packets/{packet}/sign', [PacketController::class, 'sign'])->name('packets.sign');
    Route::get('/packets/{packet}/pdf/{docKey?}', [ExportController::class, 'pdf'])
        ->where('docKey', implode('|', ScmDocuments::ORDER))->name('packets.pdf');

    Route::put('/packets/{packet}/narratives', [NarrativeController::class, 'upsert'])
        ->middleware('permission:scm.packet.edit')->name('packets.narratives.upsert');
    Route::put('/packets/{packet}/form-interventions', [FormInterventionController::class, 'upsert'])
        ->middleware('permission:scm.packet.edit')->name('packets.form-interventions.upsert');

    Route::middleware('permission:scm.character.edit')->group(function () {
        Route::put('/packets/{packet}/character-ratings', [CharacterRatingController::class, 'upsert'])->name('packets.ratings.upsert');
        Route::post('/packets/{packet}/character-ratings/fill', [CharacterRatingController::class, 'fill'])->name('packets.ratings.fill');
        Route::post('/packets/{packet}/character-ratings/remind', [CharacterRatingController::class, 'remind'])->name('packets.ratings.remind');
    });

    Route::middleware('permission:scm.packet.view|scm.packet.view-all')->group(function () {
        Route::get('/packets/{packet}/forms/pdf', [ExportController::class, 'forms'])->name('packets.forms.pdf');
        Route::get('/packets/{packet}/xlsx', [ExportController::class, 'xlsx'])->name('packets.xlsx');
    });
});

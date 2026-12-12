<?php

use App\Http\Controllers\ALP\AlpActivityFormController;
use App\Http\Controllers\ALP\AlpAnecdotalController;
use App\Http\Controllers\ALP\AlpCertificateController;
use App\Http\Controllers\ALP\AlpConsolidatedReportController;
use App\Http\Controllers\ALP\AlpDownloadableController;
use App\Http\Controllers\ALP\AlpReportRegisterController;
use App\Http\Controllers\ALP\AlpAttendanceController;
use App\Http\Controllers\ALP\AlpAwardController;
use App\Http\Controllers\ALP\AlpController;
use App\Http\Controllers\ALP\AlpNoticeController;
use App\Http\Controllers\ALP\AlpPdfController;
use App\Http\Controllers\ALP\SeaapController;
use Illuminate\Support\Facades\Route;

// Signing, and a signer's preview of the certificates. Both outside the ALP permission group because the CID Chief may hold no ALP
// permission; the controller admits only the club's signers and managers.
Route::middleware('auth')->post('/cid/alp/cycles/{cycle}/certificates/sign', [AlpCertificateController::class, 'sign'])->name('alp.certificates.sign');
Route::middleware('auth')->get('/cid/alp/anecdotals/{report}.pdf', [AlpAnecdotalController::class, 'pdf'])->whereNumber('report')->name('alp.anecdotals.pdf');
// Activity Proposal / Activity Report (SWR-2026-0086/0087): the PDF is opened by every signer of the form, so it sits here too.
Route::middleware('auth')->get('/cid/alp/activity-forms/{report}.pdf', [AlpActivityFormController::class, 'pdf'])->whereNumber('report')->name('alp.activity-forms.pdf');
Route::middleware('auth')->get('/cid/alp/cycles/{cycle}/certificates/preview.pdf', [AlpCertificateController::class, 'preview'])->name('alp.certificates.preview');

// SEAAP (SWR-2026-0078). Outside the ALP permission group: the ALP Coordinator is known by designation and may hold no ALP
// permission; the controller decides who manages, who sees every result and which adviser sees their own.
Route::middleware('auth')->prefix('cid/alp/seaap')->name('alp.seaap.')->group(function () {
    Route::get('/', [SeaapController::class, 'index'])->name('index');
    Route::post('/', [SeaapController::class, 'store'])->name('store');
    Route::prefix('{period}')->whereNumber('period')->group(function () {
        Route::get('/', [SeaapController::class, 'show'])->name('show');
        Route::put('/', [SeaapController::class, 'update'])->name('update');
        Route::delete('/', [SeaapController::class, 'destroy'])->name('destroy');
        Route::post('/open', [SeaapController::class, 'open'])->name('open');
        Route::post('/remind', [SeaapController::class, 'remind'])->name('remind');
        Route::post('/sync', [SeaapController::class, 'sync'])->name('sync');
        Route::post('/close', [SeaapController::class, 'close'])->name('close');
        Route::post('/reopen', [SeaapController::class, 'reopen'])->name('reopen');
        Route::post('/release-all', [SeaapController::class, 'releaseAll'])->name('release-all');
        Route::get('/summary.pdf', [SeaapController::class, 'summaryPdf'])->name('summary.pdf');
        Route::get('/summary.xlsx', [SeaapController::class, 'summaryExcel'])->name('summary.xlsx');
        Route::put('/responses/{response}', [SeaapController::class, 'moderate'])->whereUuid('response')->name('moderate');
        Route::prefix('results/{cycle}/{adviser}')->whereNumber(['cycle', 'adviser'])->group(function () {
            Route::get('/', [SeaapController::class, 'result'])->name('result');
            Route::get('/result.pdf', [SeaapController::class, 'resultPdf'])->name('result.pdf');
            Route::post('/release', [SeaapController::class, 'release'])->name('release');
            Route::delete('/release', [SeaapController::class, 'unrelease'])->name('unrelease');
        });
    });
});

Route::middleware(['auth', 'permission:alp.view|alp.manage|alp.advise|alp.coordinate|alp.registrar-certify|alp.approve|alp.reports|alp.audit'])
    ->prefix('cid/alp')
    ->name('alp.')
    ->group(function () {
        Route::get('/', [AlpController::class, 'index'])->name('index');
        Route::get('/calendar', [AlpController::class, 'calendar'])->name('calendar.index');
        Route::get('/reports', [AlpReportRegisterController::class, 'hub'])->name('reports.hub');
        Route::get('/reports/{type}', AlpReportRegisterController::class)->name('reports.index');
        // Consolidated reports (SWR-2026-0075): all clubs of a school year; advisers and club coordinators see only their own clubs.
        Route::prefix('reports/consolidated/{report}')->whereAlpha('report')->group(function () {
            Route::get('/', [AlpConsolidatedReportController::class, 'show'])->name('reports.consolidated.show');
            Route::get('/pdf', [AlpConsolidatedReportController::class, 'pdf'])->name('reports.consolidated.pdf');
            Route::get('/xlsx', [AlpConsolidatedReportController::class, 'excel'])->name('reports.consolidated.xlsx');
        });
        Route::get('/downloadables', [AlpDownloadableController::class, 'index'])->name('downloadables.index');
        Route::post('/downloadables', [AlpDownloadableController::class, 'store'])->name('downloadables.store');
        Route::get('/downloadables/{downloadable}', [AlpDownloadableController::class, 'download'])->whereNumber('downloadable')->name('downloadables.download');
        Route::delete('/downloadables/{downloadable}', [AlpDownloadableController::class, 'destroy'])->whereNumber('downloadable')->name('downloadables.destroy');
        Route::get('/calendar-summary.pdf', [AlpPdfController::class, 'calendarSummary'])->name('calendar.summary.pdf');
        Route::get('/members', [AlpController::class, 'membersIndex'])->name('members.index');
        Route::get('/unassigned', [AlpController::class, 'unassignedIndex'])->name('unassigned.index');
        Route::get('/members.pdf', [AlpPdfController::class, 'membersList'])->name('members.pdf');
        Route::get('/unassigned.pdf', [AlpPdfController::class, 'unassignedList'])->name('unassigned.pdf');
        Route::post('/sync', [AlpController::class, 'sync'])->name('sync');
        Route::get('/cycles/{cycle}', [AlpController::class, 'show'])->name('cycles.show');
        Route::put('/cycles/{cycle}/program', [AlpController::class, 'updateProgram'])->name('program.update');
        Route::post('/cycles/{cycle}/transition', [AlpController::class, 'transition'])->name('cycles.transition');
        Route::get('/cycles/{cycle}/package.pdf', [AlpPdfController::class, 'package'])->name('cycles.package');
        Route::get('/cycles/{cycle}/students/search', [AlpController::class, 'searchStudents'])->name('students.search');
        Route::post('/cycles/{cycle}/members', [AlpController::class, 'storeMembers'])->name('members.store');
        Route::post('/cycles/{cycle}/members/remind', [AlpController::class, 'remind'])->name('members.remind');
        Route::post('/cycles/{cycle}/forms/remind-officers', [AlpController::class, 'remindOfficers'])->name('forms.remind-officers');
        Route::delete('/cycles/{cycle}/members/{membership}', [AlpController::class, 'destroyMember'])->name('members.destroy');
        Route::put('/cycles/{cycle}/members/{membership}/consent', [AlpController::class, 'updateConsent'])->name('members.consent');
        Route::put('/cycles/{cycle}/members/{membership}/accountability', [AlpController::class, 'updateAccountability'])->name('members.accountability');
        Route::get('/cycles/{cycle}/members/{membership}/certificate.pdf', [AlpPdfController::class, 'certificate'])->name('members.certificate');
        Route::post('/cycles/{cycle}/anecdotals', [AlpAnecdotalController::class, 'store'])->name('anecdotals.store');
        Route::post('/cycles/{cycle}/anecdotals/{report}/resend', [AlpAnecdotalController::class, 'resend'])->name('anecdotals.resend');
        Route::post('/cycles/{cycle}/anecdotals/{report}/withdraw', [AlpAnecdotalController::class, 'withdraw'])->name('anecdotals.withdraw');
        Route::get('/cycles/{cycle}/members/{membership}/consent-form.pdf', [AlpPdfController::class, 'consentForm'])->name('members.consent-form.pdf');
        // Awards (SWR-2026-0085).
        Route::post('/cycles/{cycle}/awards', [AlpAwardController::class, 'store'])->name('awards.store');
        Route::put('/cycles/{cycle}/awards/{award}', [AlpAwardController::class, 'update'])->whereNumber('award')->name('awards.update');
        Route::delete('/cycles/{cycle}/awards/{award}', [AlpAwardController::class, 'destroy'])->whereNumber('award')->name('awards.destroy');
        Route::post('/cycles/{cycle}/officers', [AlpController::class, 'storeOfficer'])->name('officers.store');
        Route::delete('/cycles/{cycle}/officers/{officer}', [AlpController::class, 'destroyOfficer'])->name('officers.destroy');
        Route::put('/cycles/{cycle}/officers/{officer}/replace', [AlpController::class, 'replaceOfficer'])->name('officers.replace');
        Route::post('/cycles/{cycle}/officers/{officer}/certify', [AlpController::class, 'certifyOfficer'])->name('officers.certify');
        Route::put('/cycles/{cycle}/documents/{document}', [AlpController::class, 'saveDocument'])->name('documents.update');
        Route::get('/cycles/{cycle}/documents/{document}.pdf', [AlpPdfController::class, 'document'])->name('documents.pdf');
        Route::post('/cycles/{cycle}/activities', [AlpController::class, 'storeActivity'])->name('activities.store');
        Route::post('/cycles/{cycle}/activities/submit-all', [AlpController::class, 'submitAllActivities'])->name('activities.submit-all');
        Route::delete('/cycles/{cycle}/activities/{activity}', [AlpController::class, 'destroyActivity'])->name('activities.destroy');
        Route::put('/cycles/{cycle}/activities/{activity}', [AlpController::class, 'updateActivity'])->name('activities.update');
        Route::get('/cycles/{cycle}/activities/{activity}/forms/{kind}', [AlpActivityFormController::class, 'show'])->whereIn('kind', ['proposal', 'report'])->name('activity-forms.show');
        Route::post('/cycles/{cycle}/activities/{activity}/forms/{kind}', [AlpActivityFormController::class, 'store'])->whereIn('kind', ['proposal', 'report'])->name('activity-forms.store');
        Route::post('/cycles/{cycle}/activities/{activity}/form-photos', [AlpActivityFormController::class, 'photo'])->name('activity-forms.photo');
        Route::get('/cycles/{cycle}/activity-form-photos/{fileId}', [AlpActivityFormController::class, 'photoFile'])->where('fileId', '[A-Za-z0-9_.=-]+')->name('activity-forms.photo.show');
        Route::post('/cycles/{cycle}/activities/{activity}/action', [AlpController::class, 'activityAction'])->name('activities.action');
        Route::get('/cycles/{cycle}/sessions/{session}/attendance.pdf', [AlpPdfController::class, 'attendance'])->name('attendance.pdf');
        Route::get('/cycles/{cycle}/attendance/grid.pdf', [AlpPdfController::class, 'attendanceGrid'])->name('attendance.grid.pdf');
        Route::get('/cycles/{cycle}/attendance', [AlpAttendanceController::class, 'index'])->name('attendance.index');
        Route::post('/cycles/{cycle}/attendance/dates', [AlpAttendanceController::class, 'storeDate'])->name('attendance.dates.store');
        Route::delete('/cycles/{cycle}/attendance/dates/{session}', [AlpAttendanceController::class, 'destroyDate'])->name('attendance.dates.destroy');
        Route::post('/cycles/{cycle}/attendance/records', [AlpAttendanceController::class, 'upsert'])->name('attendance.upsert');
        Route::post('/cycles/{cycle}/finances', [AlpController::class, 'storeFinance'])->name('finances.store');
        Route::delete('/cycles/{cycle}/finances/{entry}', [AlpController::class, 'destroyFinance'])->name('finances.destroy');
        Route::get('/cycles/{cycle}/reports/preview', [AlpController::class, 'previewReport'])->name('reports.preview');
        Route::post('/cycles/{cycle}/reports', [AlpController::class, 'storeReport'])->name('reports.store');
        Route::post('/cycles/{cycle}/reports/{report}/approve', [AlpController::class, 'approveReport'])->name('reports.approve');
        Route::get('/cycles/{cycle}/reports/{report}.pdf', [AlpPdfController::class, 'report'])->name('reports.pdf');
        // Notices (SWR-2026-0060): posted by the ALP Coordinator. Delete (SWR-2026-0065) hides a notice but keeps its record.
        Route::get('/cycles/{cycle}/notices', [AlpNoticeController::class, 'index'])->name('cycles.notices.index');
        Route::get('/notices', [AlpNoticeController::class, 'register'])->name('notices.index');
        Route::get('/notices.pdf', [AlpNoticeController::class, 'registerPdf'])->name('notices.pdf');
        Route::post('/notices', [AlpNoticeController::class, 'store'])->name('notices.store');
        Route::put('/notices/{notice}', [AlpNoticeController::class, 'update'])->whereNumber('notice')->name('notices.update');
        Route::delete('/notices/{notice}', [AlpNoticeController::class, 'destroy'])->whereNumber('notice')->name('notices.destroy');
        Route::post('/notices/{notice}/archive', [AlpNoticeController::class, 'archive'])->whereNumber('notice')->name('notices.archive');
        Route::get('/notices/{notice}/files/{file}', [AlpNoticeController::class, 'file'])->whereNumber(['notice', 'file'])->name('notices.files.show');
        Route::get('/cycles/{cycle}/files/{fileId}', [AlpController::class, 'file'])
            ->where('fileId', '[A-Za-z0-9_.=-]+')->name('files.show');
    });

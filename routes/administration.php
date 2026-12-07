<?php

use App\Http\Controllers\Administration\AnnouncementController;
use App\Http\Controllers\Administration\CoaController;
use App\Http\Controllers\Administration\CoaRequestController;
use App\Http\Controllers\Administration\NewsletterController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Administration modules — Announcements + Certificate of Appearance
|--------------------------------------------------------------------------
| Announcements: index is open to every authenticated user (they only see
| announcements addressed to them); mutations need announcements.manage.
| COA: coa.manage for Records/OCD; coa.request lets employees file requests for
| their visitors (approved by the OCD through the Approvals Inbox).
| Public QR verify routes live in web.php next to the issuance verify routes.
*/

Route::middleware(['auth'])->group(function () {
    Route::get('/announcements', [AnnouncementController::class, 'index'])->name('announcements.index');
    Route::get('/announcements/{announcement}', [AnnouncementController::class, 'show'])->whereNumber('announcement')->name('announcements.show');

    Route::middleware('permission:announcements.manage')->group(function () {
        Route::post('/announcements',                            [AnnouncementController::class, 'store'])->name('announcements.store');
        Route::put('/announcements/{announcement}',              [AnnouncementController::class, 'update'])->name('announcements.update');
        Route::post('/announcements/{announcement}/publish',     [AnnouncementController::class, 'publish'])->name('announcements.publish');
        Route::post('/announcements/{announcement}/recipients/resend-bulk', [AnnouncementController::class, 'resendBulk'])->name('announcements.recipients.resendBulk');
        Route::post('/announcements/{announcement}/recipients/{recipient}/resend', [AnnouncementController::class, 'resendRecipient'])->name('announcements.recipients.resend');
        Route::delete('/announcements/{announcement}',           [AnnouncementController::class, 'destroy'])->name('announcements.destroy');
    });

    Route::middleware('permission:coa.request')->prefix('coa-requests')->name('coa.requests.')->group(function () {
        Route::get('/',                                   [CoaRequestController::class, 'index'])->name('index');
        Route::post('/',                                  [CoaRequestController::class, 'store'])->name('store');
        Route::post('/{visit}/cancel',                    [CoaRequestController::class, 'cancel'])->name('cancel');
        Route::get('/certificates/{certificate}/pdf',     [CoaRequestController::class, 'pdf'])->name('pdf');
    });

    Route::middleware('permission:coa.manage')->prefix('coa')->name('coa.')->group(function () {
        Route::get('/',                                  [CoaController::class, 'index'])->name('index');
        Route::post('/',                                 [CoaController::class, 'store'])->name('store');
        Route::put('/{visit}',                           [CoaController::class, 'update'])->name('update');
        Route::post('/{visit}/issue',                    [CoaController::class, 'issue'])->name('issue');
        Route::post('/certificates/{certificate}/resend', [CoaController::class, 'resend'])->name('resend');
        Route::get('/certificates/{certificate}/pdf',    [CoaController::class, 'pdf'])->name('pdf');
        Route::delete('/{visit}',                        [CoaController::class, 'destroy'])->name('destroy');
    });
});

/*
|--------------------------------------------------------------------------
| Newsletter Studio (Atlas Digests): read with newsletter.view, change with newsletter.manage.
|--------------------------------------------------------------------------
*/
Route::middleware(['auth'])->prefix('newsletter')->name('newsletter.')->group(function () {
    Route::middleware('permission:newsletter.view|newsletter.manage')->group(function () {
        Route::get('/', [NewsletterController::class, 'index'])->name('index');
        Route::get('/editions/{edition}', [NewsletterController::class, 'showEdition'])->whereNumber('edition')->name('editions.show');
    });

    Route::middleware('permission:newsletter.manage')->group(function () {
        Route::put('/types/{type}', [NewsletterController::class, 'updateType'])->whereNumber('type')->name('types.update');
        Route::post('/types/{type}/preview', [NewsletterController::class, 'preview'])->whereNumber('type')->name('preview');
        Route::post('/types/{type}/test', [NewsletterController::class, 'test'])->whereNumber('type')->name('test');
        Route::post('/types/{type}/upcoming', [NewsletterController::class, 'upcoming'])->whereNumber('type')->name('upcoming');
        Route::put('/editions/{edition}', [NewsletterController::class, 'updateEdition'])->whereNumber('edition')->name('editions.update');
        Route::post('/editions/{edition}/resend-failed', [NewsletterController::class, 'resendFailed'])->whereNumber('edition')->name('editions.resend-failed');
        Route::post('/pause', [NewsletterController::class, 'pause'])->name('pause');
    });
});

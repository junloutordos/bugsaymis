<?php

use App\Http\Controllers\SoftwareRequests\SoftwareRequestController;
use App\Http\Controllers\SoftwareRequests\SoftwareRequestReviewController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth')->prefix('software-requests')->name('software-requests.')->group(function () {
    Route::get('/', [SoftwareRequestController::class, 'index'])->name('index');
    Route::get('/create', [SoftwareRequestController::class, 'create'])->name('create');
    Route::post('/', [SoftwareRequestController::class, 'store'])->name('store');
    Route::prefix('manage')->name('manage.')->group(function () {
        Route::get('/', [SoftwareRequestReviewController::class, 'queue'])->name('queue');
        Route::get('/export', [SoftwareRequestReviewController::class, 'export'])->name('export');
        Route::get('/print', [SoftwareRequestReviewController::class, 'print'])->name('print');
        Route::get('/{softwareRequest}', [SoftwareRequestReviewController::class, 'review'])->whereNumber('softwareRequest')->name('review');
        Route::delete('/{softwareRequest}', [SoftwareRequestReviewController::class, 'destroy'])->whereNumber('softwareRequest')->name('destroy');
        Route::put('/{softwareRequest}/plan', [SoftwareRequestReviewController::class, 'updatePlan'])->whereNumber('softwareRequest')->name('plan');
        Route::post('/{softwareRequest}/decision', [SoftwareRequestReviewController::class, 'decide'])->whereNumber('softwareRequest')->name('decision');
        Route::post('/{softwareRequest}/status', [SoftwareRequestReviewController::class, 'updateStatus'])->whereNumber('softwareRequest')->name('status');
        Route::post('/{softwareRequest}/retriage', [SoftwareRequestReviewController::class, 'retriage'])->whereNumber('softwareRequest')->name('retriage');
        Route::get('/{softwareRequest}/spec', [SoftwareRequestReviewController::class, 'spec'])->whereNumber('softwareRequest')->name('spec');
    });
    Route::get('/{softwareRequest}', [SoftwareRequestController::class, 'show'])->whereNumber('softwareRequest')->name('show');
    Route::post('/{softwareRequest}/comments', [SoftwareRequestController::class, 'comment'])->whereNumber('softwareRequest')->name('comments.store');
    Route::get('/{softwareRequest}/attachments/{attachment}', [SoftwareRequestController::class, 'attachment'])
        ->whereNumber(['softwareRequest', 'attachment'])->name('attachments.show');
});

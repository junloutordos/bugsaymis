<?php

use App\Http\Controllers\SoftwareRequests\SoftwareRequestController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth')->prefix('software-requests')->name('software-requests.')->group(function () {
    Route::get('/', [SoftwareRequestController::class, 'index'])->name('index');
    Route::get('/create', [SoftwareRequestController::class, 'create'])->name('create');
    Route::post('/', [SoftwareRequestController::class, 'store'])->name('store');
    Route::get('/{softwareRequest}', [SoftwareRequestController::class, 'show'])->whereNumber('softwareRequest')->name('show');
    Route::post('/{softwareRequest}/comments', [SoftwareRequestController::class, 'comment'])->whereNumber('softwareRequest')->name('comments.store');
    Route::get('/{softwareRequest}/attachments/{attachment}', [SoftwareRequestController::class, 'attachment'])
        ->whereNumber(['softwareRequest', 'attachment'])->name('attachments.show');
});

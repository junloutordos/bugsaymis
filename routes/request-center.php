<?php

use App\Http\Controllers\RequestCenter\MyRequestController;
use App\Http\Controllers\RequestCenter\PortalController;
use App\Http\Controllers\RequestCenter\PublicController;
use App\Http\Controllers\RequestCenter\QueueController;
use App\Http\Controllers\RequestCenter\SettingsController;
use Illuminate\Support\Facades\Route;

// ── Public (SWR-2026-0039): alumni, parents and representatives, no account ──
Route::prefix('requests')->name('request-center.public.')->controller(PublicController::class)->group(function () {
    Route::get('/', 'create')->middleware('throttle:60,1')->name('create');
    Route::post('/code', 'code')->middleware('throttle:rc-code')->name('code');
    Route::post('/', 'store')->middleware('throttle:rc-submit')->name('store');
    Route::get('/find', 'find')->middleware('throttle:60,1')->name('find');
    Route::post('/find', 'sendLinks')->middleware('throttle:rc-code')->name('find.send');
    Route::prefix('track/{token}')->where(['token' => '[A-Za-z0-9]{48}'])->group(function () {
        Route::get('/', 'track')->middleware('throttle:60,1')->name('track');
        Route::get('/slip', 'slip')->middleware('throttle:30,1')->name('slip');
        Route::post('/resubmit', 'resubmit')->middleware('throttle:rc-submit')->name('resubmit');
        Route::post('/cancel', 'cancel')->middleware('throttle:rc-submit')->name('cancel');
    });
});

// ── Current students ──
Route::prefix('student-portal/requests')->name('student-portal.requests.')->controller(PortalController::class)
    ->middleware(['student.portal', 'student.audit'])->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('/{rcRequest}/slip', 'slip')->name('slip');
        Route::post('/', 'store')->middleware('throttle:rc-submit')->name('store');
        Route::post('/{rcRequest}/resubmit', 'resubmit')->name('resubmit');
        Route::post('/{rcRequest}/cancel', 'cancel')->name('cancel');
    });

Route::middleware('auth')->prefix('request-center')->name('request-center.')->group(function () {
    Route::prefix('my')->name('my.')->controller(MyRequestController::class)->middleware('permission:request-center.file')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store');
        Route::get('/{rcRequest}/slip', 'slip')->name('slip');
        Route::post('/{rcRequest}/resubmit', 'resubmit')->name('resubmit');
        Route::post('/{rcRequest}/cancel', 'cancel')->name('cancel');
    });

    Route::prefix('queue')->name('queue.')->controller(QueueController::class)->middleware('permission:request-center.process')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/walk-in', 'walkIn')->name('walk-in');
        Route::post('/steps/{step}/complete', 'completeStep')->name('step');
        Route::post('/items/{item}/disapprove', 'disapprove')->name('disapprove');
        Route::post('/attachments/{attachment}/verify', 'verify')->name('verify');
        Route::get('/attachments/{attachment}', 'attachment')->name('attachment');
        Route::get('/{rcRequest}', 'show')->whereNumber('rcRequest')->name('show');
        Route::get('/{rcRequest}/slip', 'slip')->name('slip');
        Route::post('/{rcRequest}/new-link', 'newLink')->name('new-link');
        Route::post('/{rcRequest}/receive', 'receive')->name('receive');
        Route::post('/{rcRequest}/return', 'returnRequest')->name('return');
        Route::post('/{rcRequest}/release', 'release')->name('release');
    });

    Route::prefix('settings')->name('settings.')->controller(SettingsController::class)->middleware('permission:request-center.manage')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/documents', 'store')->name('documents.store');
        Route::put('/documents/{type}', 'update')->name('documents.update');
        Route::put('/general', 'general')->name('general');
        Route::put('/sequences', 'sequences')->name('sequences');
    });
});

<?php

use App\Http\Controllers\RequestCenter\CollectionsController;
use App\Http\Controllers\RequestCenter\CounterController;
use App\Http\Controllers\RequestCenter\DashboardController;
use App\Http\Controllers\RequestCenter\DisplayController;
use App\Http\Controllers\RequestCenter\LineController;
use App\Http\Controllers\RequestCenter\MyRequestController;
use App\Http\Controllers\RequestCenter\PortalController;
use App\Http\Controllers\RequestCenter\PublicController;
use App\Http\Controllers\RequestCenter\QueueController;
use App\Http\Controllers\RequestCenter\SettingsController;
use Illuminate\Support\Facades\Route;

// ── Public (SWR-2026-0039): alumni, parents and representatives, no account ──
Route::prefix('requests')->name('request-center.public.')->controller(PublicController::class)->group(function () {
    Route::get('/', 'create')->middleware('throttle:rc-view')->name('create');
    Route::post('/code', 'code')->middleware('throttle:rc-code')->name('code');
    Route::post('/', 'store')->middleware('throttle:rc-submit')->name('store');
    Route::get('/find', 'find')->middleware('throttle:rc-view')->name('find');
    Route::post('/find', 'sendLinks')->middleware('throttle:rc-code')->name('find.send');
    Route::prefix('track/{token}')->where(['token' => '[A-Za-z0-9]{48}'])->group(function () {
        Route::get('/', 'track')->middleware('throttle:rc-view')->name('track');
        Route::get('/slip', 'slip')->middleware('throttle:rc-view')->name('slip');
        Route::get('/survey', 'survey')->middleware('throttle:rc-view')->name('survey');
        Route::post('/survey', 'answerSurvey')->middleware('throttle:rc-submit')->name('survey.store');
        Route::get('/order-of-payment', 'order')->middleware('throttle:rc-view')->name('order');
        Route::post('/resubmit', 'resubmit')->middleware('throttle:rc-submit')->name('resubmit');
        Route::post('/cancel', 'cancel')->middleware('throttle:rc-submit')->name('cancel');
    });
});

// ── Rating shown at the window: a signed link that opens the survey and nothing else ──
Route::prefix('requests/rate/{rcRequest}')->whereNumber('rcRequest')->middleware('signed:relative')->controller(PublicController::class)->group(function () {
    Route::get('/', 'rate')->middleware('throttle:rc-view')->name('request-center.public.rate');
    Route::post('/', 'answerRate')->middleware('throttle:rc-submit')->name('request-center.public.rate.store');
});

// ── Walk-in queue on the client's phone, no account ──
Route::prefix('requests/queue')->controller(LineController::class)->group(function () {
    Route::get('/join/{code}', 'join')->where('code', '[a-f0-9]{16}')->middleware('throttle:rc-join')->name('request-center.public.queue.join');
    Route::post('/join/{code}', 'store')->where('code', '[a-f0-9]{16}')->middleware('throttle:rc-join')->name('request-center.public.queue.store');
    Route::prefix('ticket/{token}')->where(['token' => '[A-Za-z0-9]{48}'])->middleware('throttle:rc-ticket')->name('request-center.line.')->group(function () {
        Route::get('/', 'show')->name('ticket');
        Route::get('/data', 'data')->name('data');
        Route::get('/survey', 'survey')->name('survey');
        Route::post('/survey', 'answerSurvey')->name('survey.store');
        Route::get('/manifest.webmanifest', 'manifest')->name('manifest');
        Route::post('/on-my-way', 'acknowledge')->name('ack');
        Route::post('/leave', 'leave')->name('leave');
        Route::post('/notify', 'notify')->name('notify');
    });
});

// ── Waiting-room screen: opened with its key, no login ──
Route::get('/requests/display/{key}', [DisplayController::class, 'show'])->middleware('throttle:rc-view')->name('request-center.display');
Route::get('/requests/display/{key}/data', [DisplayController::class, 'data'])->middleware('throttle:rc-display')->name('request-center.display.data');

// ── Current students ──
Route::prefix('student-portal/requests')->name('student-portal.requests.')->controller(PortalController::class)
    ->middleware(['student.portal', 'student.audit'])->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('/{rcRequest}/slip', 'slip')->name('slip');
        Route::get('/{rcRequest}/order-of-payment', 'order')->name('order');
        Route::get('/{rcRequest}/survey', 'survey')->name('survey');
        Route::post('/{rcRequest}/survey', 'answerSurvey')->name('survey.store');
        Route::post('/', 'store')->middleware('throttle:rc-submit')->name('store');
        Route::post('/{rcRequest}/resubmit', 'resubmit')->name('resubmit');
        Route::post('/{rcRequest}/cancel', 'cancel')->name('cancel');
    });

Route::middleware('auth')->prefix('request-center')->name('request-center.')->group(function () {
    Route::prefix('my')->name('my.')->controller(MyRequestController::class)->middleware('permission:request-center.file')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store');
        Route::get('/{rcRequest}/slip', 'slip')->name('slip');
        Route::get('/{rcRequest}/order-of-payment', 'order')->name('order');
        Route::get('/{rcRequest}/survey', 'survey')->name('survey');
        Route::post('/{rcRequest}/survey', 'answerSurvey')->name('survey.store');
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
        Route::get('/{rcRequest}/order-of-payment', 'order')->name('order');
        Route::post('/{rcRequest}/resubmit', 'resubmit')->name('resubmit');
        Route::post('/{rcRequest}/new-link', 'newLink')->name('new-link');
        Route::post('/{rcRequest}/receive', 'receive')->name('receive');
        Route::post('/{rcRequest}/return', 'returnRequest')->name('return');
        Route::post('/{rcRequest}/release', 'release')->name('release');
    });

    Route::middleware('permission:request-center.reports')->group(function () {
        Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard.index');
        Route::get('/dashboard/export', [DashboardController::class, 'export'])->name('dashboard.export');
    });

    Route::middleware('permission:request-center.process')->group(function () {
        Route::get('/collections', [CollectionsController::class, 'index'])->name('collections.index');
        Route::get('/collections/export', [CollectionsController::class, 'export'])->name('collections.export');

        Route::prefix('counter')->name('counter.')->controller(CounterController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::post('/tickets', 'issue')->name('issue');
            Route::get('/tickets/{ticket}/print', 'print')->name('print');
            Route::post('/windows/{window}/call', 'call')->name('call');
            Route::post('/windows/{window}/next', 'next')->name('next');
            Route::post('/lines/{line}', 'line')->name('line');
            Route::post('/tickets/{ticket}/priority', 'priority')->name('priority');
            Route::post('/tickets/{ticket}/{action}', 'act')->whereIn('action', ['recall', 'done', 'no-show', 'transfer'])->name('act');
        });
    });

    Route::prefix('settings')->name('settings.')->controller(SettingsController::class)->middleware('permission:request-center.manage')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/documents', 'store')->name('documents.store');
        Route::put('/documents/{type}', 'update')->name('documents.update');
        Route::put('/general', 'general')->name('general');
        Route::put('/sequences', 'sequences')->name('sequences');
        Route::post('/lines', 'line')->name('lines.store');
        Route::put('/lines/{line}', 'line')->name('lines.update');
        Route::post('/windows', 'window')->name('windows.store');
        Route::put('/windows/{window}', 'window')->name('windows.update');
        Route::post('/display-key', 'newDisplayKey')->name('display-key');
    });
});

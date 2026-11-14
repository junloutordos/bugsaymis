<?php

use App\Http\Controllers\Calendar\CalendarEventController;
use App\Http\Controllers\Calendar\GoogleConnectionController;
use Illuminate\Support\Facades\Route;

/*
| My Calendar — employee-only full-screen calendar with personal events, reminders and Google sync.
*/
Route::middleware(['web', 'auth', 'pshs.email', 'verified', 'employee'])
    ->prefix('calendar')
    ->name('calendar.')
    ->group(function () {
        Route::get('/', [CalendarEventController::class, 'page'])->name('index');

        Route::get('/events', [CalendarEventController::class, 'index'])->name('events.index');
        Route::post('/events', [CalendarEventController::class, 'store'])->name('events.store');
        Route::patch('/events/{event}', [CalendarEventController::class, 'update'])->whereNumber('event')->name('events.update');
        Route::delete('/events/{event}', [CalendarEventController::class, 'destroy'])->whereNumber('event')->name('events.destroy');

        Route::get('/google/connect', [GoogleConnectionController::class, 'connect'])->name('google.connect');
        Route::get('/google/callback', [GoogleConnectionController::class, 'callback'])->name('google.callback');
        Route::post('/google/sync', [GoogleConnectionController::class, 'sync'])->name('google.sync');
        Route::delete('/google', [GoogleConnectionController::class, 'disconnect'])->name('google.disconnect');
    });

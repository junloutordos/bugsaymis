<?php

use App\Http\Controllers\Planning\CalendarManageController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Planning — Calendar of Activities (SWR-2026-0003)
|--------------------------------------------------------------------------
| Everyone signed in can view the calendar (budget stripped server-side);
| encoding, import and cancelling need planning.calendar.manage.
*/

Route::middleware(['web', 'auth', 'verified'])->prefix('planning/calendar')->name('planning.calendar.')->group(function () {

    Route::middleware('permission:planning.calendar.manage')->group(function () {
        Route::get('/manage', [CalendarManageController::class, 'index'])->name('manage');
        Route::post('/activities', [CalendarManageController::class, 'store'])->name('activities.store');
        Route::put('/activities/{activity}', [CalendarManageController::class, 'update'])->name('activities.update');
        Route::post('/activities/{activity}/cancel', [CalendarManageController::class, 'cancel'])->name('activities.cancel');
        Route::post('/import', [CalendarManageController::class, 'import'])->name('import');
    });
});

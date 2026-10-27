<?php

use App\Http\Controllers\Planning\CalendarBudgetReportController;
use App\Http\Controllers\Planning\CalendarChangeRequestController;
use App\Http\Controllers\Planning\CalendarController;
use App\Http\Controllers\Planning\CalendarManageController;
use App\Http\Controllers\Planning\CalendarProposalController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Planning — Calendar of Activities (SWR-2026-0003)
|--------------------------------------------------------------------------
| Everyone signed in can view the calendar (budget stripped server-side);
| encoding, import and cancelling need planning.calendar.manage.
*/

Route::middleware(['web', 'auth', 'verified'])->prefix('planning/calendar')->name('planning.calendar.')->group(function () {

    Route::get('/', [CalendarController::class, 'index'])->name('index');

    Route::middleware('permission:planning.calendar.budget')->group(function () {
        Route::get('/budget-report', [CalendarBudgetReportController::class, 'index'])->name('budget-report');
        Route::get('/budget-report/export', [CalendarBudgetReportController::class, 'export'])->name('budget-report.export');
    });

    // Encoding a calendar means handling budgets, so both permissions are required (comma = ALL).
    Route::middleware('permission:planning.calendar.manage,planning.calendar.budget')->group(function () {
        Route::get('/manage', [CalendarManageController::class, 'index'])->name('manage');
        Route::post('/activities', [CalendarManageController::class, 'store'])->name('activities.store');
        Route::put('/activities/{activity}', [CalendarManageController::class, 'update'])->name('activities.update');
        Route::post('/activities/{activity}/cancel', [CalendarManageController::class, 'cancel'])->name('activities.cancel');
        Route::post('/import', [CalendarManageController::class, 'import'])->name('import');
    });
});

// Proposal wizard (flowchart steps 1–5) — anyone who can file in Document Tracking.
Route::middleware(['web', 'auth', 'verified', 'permission:documents.view', 'throttle:60,1'])->prefix('planning/proposals')->name('planning.proposals.')->group(function () {
    Route::get('/options', [CalendarProposalController::class, 'options'])->name('options');
    Route::post('/', [CalendarProposalController::class, 'start'])->middleware('throttle:40,60')->name('start'); // start/discard loops can't probe budgets quickly
    Route::get('/{proposal}', [CalendarProposalController::class, 'show'])->name('show');
    Route::post('/{proposal}/cancellations', [CalendarProposalController::class, 'cancellations'])->name('cancellations');
    Route::post('/{proposal}/dates', [CalendarProposalController::class, 'dates'])->name('dates');
    Route::delete('/{proposal}', [CalendarProposalController::class, 'discard'])->name('discard');
});

// Date-holder confirmation (flowchart step 5) — the holder, or a Planning Officer for escalated ones.
Route::middleware(['web', 'auth', 'verified'])->prefix('planning/change-requests')->name('planning.change-requests.')->group(function () {
    Route::get('/', [CalendarChangeRequestController::class, 'index'])->name('index');
    Route::post('/{changeRequest}/respond', [CalendarChangeRequestController::class, 'respond'])->name('respond');
});

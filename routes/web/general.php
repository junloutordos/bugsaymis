<?php

use Illuminate\Support\Facades\Route;


    // Dashboard (handled by controller)
    Route::get('/dashboard', [\App\Http\Controllers\DashboardController::class, 'index'])
        ->middleware(['verified'])
        ->name('dashboard');
    Route::get('/dashboard/calendar-events', [\App\Http\Controllers\DashboardController::class, 'calendarEvents'])
        ->middleware(['verified'])
        ->name('dashboard.calendar-events');

    // Executive Dashboard — cross-system analytics for top management
    Route::middleware('permission:executive.dashboard.view')->group(function () {
        Route::get('/executive-dashboard', [\App\Http\Controllers\ExecutiveDashboardController::class, 'index'])
            ->name('executive.dashboard');
        Route::post('/executive-dashboard/refresh', [\App\Http\Controllers\ExecutiveDashboardController::class, 'refresh'])
            ->name('executive.dashboard.refresh');
    });

    Route::get('/general-services/dashboard', [\App\Http\Controllers\GeneralServicesDashboardController::class, 'index'])
        ->name('general-services.dashboard');
    Route::get('/general-services/dashboard/events', [\App\Http\Controllers\GeneralServicesDashboardController::class, 'events'])
        ->name('general-services.dashboard.events');

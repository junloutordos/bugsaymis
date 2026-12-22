<?php

use Illuminate\Support\Facades\Route;

// ── Atlas Module Monitor ──────────────────────────────────────────────────────
Route::middleware(['auth', 'permission:atlas.modules.view'])
    ->prefix('atlas')
    ->name('atlas.')
    ->group(function () {
        Route::get('/modules', [\App\Http\Controllers\Atlas\AtlasModuleController::class, 'index'])
            ->name('modules.index');
        Route::post('/modules/refresh', [\App\Http\Controllers\Atlas\AtlasModuleController::class, 'refresh'])
            ->name('modules.refresh');
        Route::get('/modules/{key}/metrics', [\App\Http\Controllers\Atlas\AtlasModuleController::class, 'moduleMetrics'])
            ->name('modules.metrics');
        Route::post('/modules/{key}/maturity', [\App\Http\Controllers\Atlas\AtlasModuleController::class, 'saveMaturity'])
            ->name('modules.maturity.save');
        Route::post('/modules/{key}/settings', [\App\Http\Controllers\Atlas\AtlasModuleController::class, 'saveSettings'])
            ->name('modules.settings.save');
    });

// ── Atlas WatchTower (app telemetry monitoring) ───────────────────────────────
Route::middleware(['auth', 'permission:atlas.watchtower.view'])
    ->prefix('atlas/watchtower')
    ->name('atlas.watchtower.')
    ->group(function () {
        Route::get('/', [\App\Http\Controllers\Atlas\AtlasWatchTowerController::class, 'index'])
            ->name('index');
        Route::get('/command', [\App\Http\Controllers\Atlas\AtlasWatchTowerController::class, 'command'])
            ->name('command');
        Route::get('/cost', [\App\Http\Controllers\Atlas\AtlasWatchTowerController::class, 'cost'])
            ->name('cost');
        Route::get('/cost/export', [\App\Http\Controllers\Atlas\AtlasWatchTowerController::class, 'exportCost'])
            ->name('cost.export');
        Route::get('/usage', [\App\Http\Controllers\Atlas\AtlasWatchTowerController::class, 'usage'])
            ->name('usage');
        Route::get('/usage/export', [\App\Http\Controllers\Atlas\AtlasWatchTowerController::class, 'exportUsage'])
            ->name('usage.export');
        Route::get('/active-users', [\App\Http\Controllers\Atlas\AtlasWatchTowerController::class, 'activeUsers'])
            ->name('active-users');
        Route::get('/live-access', [\App\Http\Controllers\Atlas\LiveAccessController::class, 'show'])
            ->name('live-access');
        Route::get('/live-access/history', [\App\Http\Controllers\Atlas\LiveAccessController::class, 'history'])
            ->name('live-access.history');
        Route::get('/cloud-flow', [\App\Http\Controllers\Atlas\LiveAccessController::class, 'flow'])
            ->name('cloud-flow');
        Route::get('/threats', [\App\Http\Controllers\Atlas\LiveAccessController::class, 'threats'])
            ->name('threats');
        Route::get('/atlasgo-users', [\App\Http\Controllers\Atlas\AtlasWatchTowerController::class, 'atlasGoUsers'])
            ->name('atlasgo-users');
        Route::get('/mfa', [\App\Http\Controllers\Atlas\AtlasWatchTowerController::class, 'mfaCoverage'])
            ->name('mfa');
        Route::get('/users/{user}/activity', [\App\Http\Controllers\Atlas\AtlasWatchTowerController::class, 'userActivity'])
            ->name('user-activity');
    });

// ── Atlas Workspace Sync (Google Workspace directory reconciliation) ──────────
Route::middleware(['auth', 'permission:atlas.workspace-sync.view'])
    ->prefix('atlas/workspace-sync')
    ->name('atlas.workspace-sync.')
    ->group(function () {
        Route::get('/', [\App\Http\Controllers\Atlas\WorkspaceSyncController::class, 'index'])
            ->name('index');

        Route::middleware('permission:atlas.workspace-sync.manage')->group(function () {
            Route::post('/scan', [\App\Http\Controllers\Atlas\WorkspaceSyncController::class, 'runScan'])
                ->name('scan');
            Route::post('/{proposal}/approve', [\App\Http\Controllers\Atlas\WorkspaceSyncController::class, 'approve'])
                ->name('approve');
            Route::post('/{proposal}/reject', [\App\Http\Controllers\Atlas\WorkspaceSyncController::class, 'reject'])
                ->name('reject');
        });
    });

// ── Error Reports ─────────────────────────────────────────────────────────────
Route::middleware('auth')->prefix('error-reports')->name('error-reports.')->group(function () {
    Route::post('/',              [\App\Http\Controllers\ErrorReportController::class, 'store'])      ->middleware('throttle:30,1')->name('store');
    Route::post('/evaluate',      [\App\Http\Controllers\ErrorReportController::class, 'evaluate'])   ->middleware('throttle:30,1')->name('evaluate');
    Route::get('/my',            [\App\Http\Controllers\ErrorReportController::class, 'myReports'])  ->name('my');
    Route::post('/{errorReport}/me-too', [\App\Http\Controllers\ErrorReportController::class, 'meToo'])->middleware('throttle:30,1')->name('me-too');
    Route::post('/{errorReport}/reopen', [\App\Http\Controllers\ErrorReportController::class, 'reopen'])->middleware('throttle:30,1')->name('reopen');
    Route::get('/{errorReport}/screenshot', [\App\Http\Controllers\ErrorReportController::class, 'screenshot'])->name('screenshot');
    Route::middleware('permission:error-reports.manage')->group(function () {
        Route::get('/',              [\App\Http\Controllers\ErrorReportController::class, 'index'])        ->name('index');
        Route::get('/dashboard',     [\App\Http\Controllers\ErrorReportController::class, 'dashboard'])     ->name('dashboard');
        Route::get('/export',        [\App\Http\Controllers\ErrorReportController::class, 'export'])        ->name('export');
        Route::get('/print/log',     [\App\Http\Controllers\ErrorReportController::class, 'printLog'])      ->name('print.log');
        Route::get('/print/summary', [\App\Http\Controllers\ErrorReportController::class, 'printSummary'])  ->name('print.summary');
        Route::put('/{errorReport}', [\App\Http\Controllers\ErrorReportController::class, 'update'])        ->name('update');
    });
});

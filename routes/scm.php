<?php

use App\Http\Controllers\SCM\SettingsController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| SCM Documents Module Routes
|--------------------------------------------------------------------------
| Permissions: scm.packet.view|view-all|edit|submit|check|lock|unlock, scm.character.edit,
| scm.config.manage, scm.guidance.context. Section scope is enforced in ScmAccess.
*/

Route::middleware(['auth'])->prefix('scm')->name('scm.')->group(function () {
    Route::middleware('permission:scm.config.manage')->prefix('settings')->name('settings.')->group(function () {
        Route::get('/', [SettingsController::class, 'index'])->name('index');
        Route::post('/groups', [SettingsController::class, 'storeGroup'])->name('groups.store');
        Route::post('/groups/copy-forward', [SettingsController::class, 'copyForward'])->name('groups.copy-forward');
        Route::put('/groups/{group}', [SettingsController::class, 'updateGroup'])->name('groups.update');
        Route::delete('/groups/{group}', [SettingsController::class, 'destroyGroup'])->name('groups.destroy');
        Route::put('/rules', [SettingsController::class, 'updateRules'])->name('rules.update');
        Route::put('/signatories', [SettingsController::class, 'updateSignatories'])->name('signatories.update');
    });
});

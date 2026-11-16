<?php

use App\Http\Controllers\Auth\MfaChallengeController;
use App\Http\Controllers\Auth\MfaSetupController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| MFA (TOTP) — second factor after Google sign-in
|--------------------------------------------------------------------------
| Every route here is exempt from EnsureMfa (route names start with "mfa.").
*/
Route::middleware('auth')->prefix('mfa')->name('mfa.')->group(function () {
    Route::get('/challenge', [MfaChallengeController::class, 'show'])->name('challenge');
    Route::post('/challenge', [MfaChallengeController::class, 'verify'])->middleware('throttle:30,1')->name('challenge.verify');
    Route::post('/challenge/recovery', [MfaChallengeController::class, 'recovery'])->middleware('throttle:30,1')->name('challenge.recovery');

    Route::get('/setup', [MfaSetupController::class, 'show'])->name('setup');
});

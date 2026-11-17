<?php

use App\Http\Controllers\Admin\MfaPolicyController;
use App\Http\Controllers\Auth\MfaChallengeController;
use App\Http\Controllers\Auth\MfaSetupController;
use App\Http\Controllers\Auth\MfaStepUpController;
use App\Http\Controllers\Auth\MfaTrustController;
use App\Http\Controllers\Auth\PasskeyController;
use App\Http\Controllers\MfaGuideController;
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

    // Passkeys (WebAuthn). Every route below answers 404 unless mfa.passkeys.enabled is on.
    Route::middleware('passkeys.enabled')->group(function () {
        Route::post('/challenge/passkey/options', [MfaChallengeController::class, 'passkeyOptions'])->middleware('throttle:30,1')->name('challenge.passkey.options');
        Route::post('/challenge/passkey/verify', [MfaChallengeController::class, 'passkeyVerify'])->middleware('throttle:30,1')->name('challenge.passkey.verify');
        Route::post('/step-up/passkey/options', [MfaStepUpController::class, 'passkeyOptions'])->middleware('throttle:30,1')->name('step-up.passkey.options');
        Route::post('/step-up/passkey/verify', [MfaStepUpController::class, 'passkeyVerify'])->middleware('throttle:30,1')->name('step-up.passkey.verify');

        // Managing your own passkeys: normal gate (must be verified) plus a fresh code.
        Route::middleware('mfa.fresh')->group(function () {
            Route::post('/passkeys/options', [PasskeyController::class, 'options'])->middleware('throttle:30,1')->name('passkeys.options');
            Route::post('/passkeys', [PasskeyController::class, 'store'])->middleware('throttle:30,1')->name('passkeys.store');
            Route::patch('/passkeys/{passkey}', [PasskeyController::class, 'update'])->whereNumber('passkey')->name('passkeys.update');
            Route::delete('/passkeys/{passkey}', [PasskeyController::class, 'destroy'])->whereNumber('passkey')->name('passkeys.destroy');
        });
    });

    // "Trust this browser?" after a correct code. Normal EnsureMfa gate applies: the session must already be verified.
    Route::get('/trust', [MfaTrustController::class, 'show'])->name('trust');
    Route::post('/trust', [MfaTrustController::class, 'store'])->middleware('throttle:30,1')->name('trust.store');
    Route::post('/trust/skip', [MfaTrustController::class, 'skip'])->middleware('throttle:30,1')->name('trust.skip');

    Route::get('/guide', [MfaGuideController::class, 'show'])->name('guide');

    Route::get('/setup', [MfaSetupController::class, 'show'])->name('setup');
    Route::post('/setup/begin', [MfaSetupController::class, 'begin'])->middleware('throttle:20,1')->name('setup.begin');
    Route::post('/setup/confirm', [MfaSetupController::class, 'confirm'])->middleware('throttle:30,1')->name('setup.confirm');

    // Step-up: re-prove a code before a sensitive action (EnsureMfa still applies: you must already be verified).
    Route::get('/step-up', [MfaStepUpController::class, 'show'])->name('step-up');
    Route::post('/step-up', [MfaStepUpController::class, 'verify'])->middleware('throttle:30,1')->name('step-up.verify');

    // Below this line the normal EnsureMfa gate applies (enrolled users must be verified).
    Route::post('/recovery/regenerate', [MfaSetupController::class, 'regenerate'])->middleware('throttle:30,1')->name('recovery.regenerate');
    Route::get('/devices', [MfaSetupController::class, 'devices'])->name('devices');
    Route::delete('/devices/{device}', [MfaSetupController::class, 'destroyDevice'])->whereNumber('device')->name('devices.destroy');
    Route::post('/devices/revoke-all', [MfaSetupController::class, 'revokeAllDevices'])->name('devices.revoke-all');
});

/*
| Administration: enforcement date, exemptions, resets. Normal EnsureMfa gate applies.
*/
Route::middleware('auth')->prefix('admin')->group(function () {
    Route::middleware('permission:mfa.policy.manage|users.mfa.reset')->group(function () {
        Route::get('/mfa-policy', [MfaPolicyController::class, 'index'])->name('admin.mfa-policy.index');
        Route::get('/mfa-policy/users', [MfaPolicyController::class, 'users'])->name('admin.mfa-policy.users');
    });

    Route::middleware('permission:mfa.policy.manage')->group(function () {
        Route::put('/mfa-policy', [MfaPolicyController::class, 'update'])->middleware('mfa.fresh')->name('admin.mfa-policy.update');
        Route::post('/mfa-policy/exempt', [MfaPolicyController::class, 'exempt'])->middleware('mfa.fresh')->name('admin.mfa-policy.exempt');
        Route::post('/mfa/remind', [MfaPolicyController::class, 'remind'])->middleware('throttle:10,1')->name('admin.mfa.remind');
        Route::delete('/mfa-policy/exempt/{user}', [MfaPolicyController::class, 'destroyExemption'])->whereNumber('user')->name('admin.mfa-policy.exempt.destroy');
    });

    Route::post('/mfa/reset', [MfaPolicyController::class, 'reset'])->middleware(['permission:users.mfa.reset', 'mfa.fresh'])->name('admin.mfa.reset');
});

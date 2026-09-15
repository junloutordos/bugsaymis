<?php

use App\Http\Controllers\Api\AdmsPushController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Direct ADMS device push (FacePro2 and any future internet-connected
| biometric terminal)
|--------------------------------------------------------------------------
|
| Paths are firmware-fixed by the ADMS/iClock protocol — devices only let
| you configure a server host/port, not a custom path — so these must stay
| exactly /iclock/*. Excluded from CSRF in bootstrap/app.php. No session
| auth: devices authenticate via their own hardware serial number
| (?SN=...) checked against biometric_devices inside AdmsPushController.
|
*/

Route::middleware('throttle:120,1')->group(function () {
    Route::match(['get', 'post'], '/iclock/cdata', [AdmsPushController::class, 'cdata'])
        ->name('adms.cdata');
    Route::get('/iclock/getrequest', [AdmsPushController::class, 'getrequest'])
        ->name('adms.getrequest');
    Route::post('/iclock/devicecmd', [AdmsPushController::class, 'devicecmd'])
        ->name('adms.devicecmd');
});

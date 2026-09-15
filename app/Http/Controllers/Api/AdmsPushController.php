<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BiometricDevice;
use App\Services\HR\BiometricPunchProcessor;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

/**
 * Handles the Granding/ZKTeco-family ADMS push protocol for biometric
 * terminals that connect straight to the internet (no Atlas Sentinel
 * relay) — e.g. the FacePro2. Paths, query params, and the plain-text
 * response contract are firmware-fixed, not a convention this app chose.
 *
 * The handshake's exact Key=Value fields are a conservative minimal set,
 * unverified against the physical FacePro2 unit (ADMS is not an officially
 * published protocol) — see
 * docs/superpowers/specs/2026-09-15-facepro2-adms-direct-integration-design.md
 * for what to check once the real device is reachable.
 */
class AdmsPushController extends Controller
{
    public function __construct(private readonly BiometricPunchProcessor $processor)
    {
    }

    public function cdata(Request $request)
    {
        $device = $this->authenticateDevice($request);

        if ($request->isMethod('get')) {
            return $this->handshake();
        }

        $table = strtoupper((string) $request->query('table'));

        if ($table === 'ATTLOG') {
            $result = $this->processor->process($request->getContent(), $device->device_key, $device->label);

            Log::info('ADMS ATTLOG push processed', ['serial_number' => $device->serial_number] + $result);
        }

        return $this->ok();
    }

    public function getrequest(Request $request)
    {
        $this->authenticateDevice($request);

        // No remote-management commands (user add/delete, etc.) are
        // implemented yet — always tell the device there's nothing to do.
        return $this->ok();
    }

    public function devicecmd(Request $request)
    {
        $this->authenticateDevice($request);

        return $this->ok();
    }

    private function authenticateDevice(Request $request): BiometricDevice
    {
        $serialNumber = (string) $request->query('SN');

        $device = BiometricDevice::where('serial_number', $serialNumber)
            ->where('connection_mode', 'adms_direct')
            ->where('is_active', true)
            ->first();

        if (! $device) {
            Log::warning('ADMS push rejected: unregistered or inactive serial number', ['SN' => $serialNumber]);
            abort(403, 'Unregistered device.');
        }

        $device->update(['last_relay_at' => now()]);

        return $device;
    }

    private function handshake(): Response
    {
        $body = implode("\n", [
            'GET OPTION FROM: SERVER',
            'Stamp=9999',
            'OpStamp=9999',
            'ErrorDelay=30',
            'Delay=30',
            'TransTimes=00:00;23:59',
            'TransInterval=1',
            'TransFlag=1111000000',
            'Realtime=1',
            'Encrypt=0',
        ]);

        return response($body, 200)->header('Content-Type', 'text/plain');
    }

    private function ok(): Response
    {
        return response('OK', 200)->header('Content-Type', 'text/plain');
    }
}

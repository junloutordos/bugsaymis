<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BiometricDevice;
use App\Services\HR\BiometricPunchProcessor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BiometricPunchIngestController extends Controller
{
    public function store(Request $request, BiometricPunchProcessor $processor): JsonResponse
    {
        $bridge = BiometricDevice::where('ict_equipment_device_id', $request->user()->id)
            ->where('is_active', true)
            ->first();

        if (! $bridge) {
            abort(403, 'This Atlas Sentinel device is not registered as a biometric bridge.');
        }

        $validated = $request->validate([
            'raw_body' => ['required', 'string', 'max:100000'],
        ]);

        $result = $processor->process($validated['raw_body'], $bridge->device_key, $bridge->label);

        $bridge->update(['last_relay_at' => now()]);

        return response()->json(['status' => 'ok'] + $result);
    }
}

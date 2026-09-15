<?php

namespace Tests\Feature\HR;

use App\Models\BiometricDevice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BiometricDeviceDirectAdmsTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_direct_adms_device_can_be_created_without_an_ict_equipment_link(): void
    {
        $device = BiometricDevice::create([
            'serial_number'   => 'FP2-ABC123',
            'connection_mode' => 'adms_direct',
            'device_key'      => 'FP2-ABC123',
            'label'           => 'Main Entrance FacePro2',
            'is_active'       => true,
        ]);

        $this->assertDatabaseHas('biometric_devices', [
            'id'                      => $device->id,
            'serial_number'           => 'FP2-ABC123',
            'connection_mode'         => 'adms_direct',
            'ict_equipment_device_id' => null,
        ]);
    }

    public function test_existing_bridge_devices_default_to_bridge_connection_mode(): void
    {
        $device = BiometricDevice::create([
            'ict_equipment_device_id' => null,
            'device_key'              => 'guardhouse-gt200',
            'label'                   => 'Main Gate Guardhouse',
            'is_active'               => true,
        ]);

        $this->assertSame('bridge', $device->fresh()->connection_mode);
    }
}

<?php

namespace Tests\Feature\Api;

use App\Events\BiometricPunchRecorded;
use App\Models\BiometricDevice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class AdmsPushControllerTest extends TestCase
{
    use RefreshDatabase;

    private function makeAdmsDevice(string $sn = 'FP2-ABC123'): BiometricDevice
    {
        return BiometricDevice::create([
            'serial_number'   => $sn,
            'connection_mode' => 'adms_direct',
            'device_key'      => $sn,
            'label'           => 'Main Entrance FacePro2',
            'is_active'       => true,
        ]);
    }

    public function test_handshake_from_a_registered_device_returns_config_text(): void
    {
        $this->makeAdmsDevice();

        $response = $this->get('/iclock/cdata?SN=FP2-ABC123&options=all&pushver=2.4.0');

        $response->assertOk();
        $response->assertSee('GET OPTION FROM: SERVER');
    }

    public function test_handshake_from_an_unregistered_serial_is_rejected(): void
    {
        $response = $this->get('/iclock/cdata?SN=UNKNOWN-SN&options=all');

        $response->assertForbidden();
    }

    public function test_attlog_push_from_a_registered_device_is_ingested_and_triggers_dtr(): void
    {
        Event::fake([BiometricPunchRecorded::class]);

        $device = $this->makeAdmsDevice();
        $employee = User::factory()->create(['badge_id' => '101']);

        $response = $this->call(
            'POST',
            '/iclock/cdata?SN=FP2-ABC123&table=ATTLOG',
            [], [], [],
            ['CONTENT_TYPE' => 'text/plain'],
            "101\t2026-09-10 08:00:00\t0\t1"
        );

        $response->assertOk();
        $response->assertSee('OK');

        $this->assertDatabaseHas('biometric_logs', [
            'device_employee_id' => '101',
            'user_id'            => $employee->id,
            'device_id'          => 'FP2-ABC123',
            'source'             => 'api',
        ]);

        $this->assertDatabaseHas('dtr_records', [
            'user_id'   => $employee->id,
            'work_date' => '2026-09-10',
        ]);

        $this->assertNotNull($device->fresh()->last_relay_at);

        Event::assertDispatched(BiometricPunchRecorded::class);
    }

    public function test_attlog_push_from_an_unregistered_serial_is_rejected_and_nothing_is_written(): void
    {
        $response = $this->call(
            'POST',
            '/iclock/cdata?SN=UNKNOWN-SN&table=ATTLOG',
            [], [], [],
            ['CONTENT_TYPE' => 'text/plain'],
            "101\t2026-09-10 08:00:00\t0\t1"
        );

        $response->assertForbidden();
        $this->assertDatabaseCount('biometric_logs', 0);
    }

    public function test_getrequest_from_a_registered_device_returns_ok(): void
    {
        $this->makeAdmsDevice();

        $response = $this->get('/iclock/getrequest?SN=FP2-ABC123');

        $response->assertOk();
        $response->assertSee('OK');
    }

    public function test_devicecmd_from_a_registered_device_returns_ok(): void
    {
        $this->makeAdmsDevice();

        $response = $this->post('/iclock/devicecmd?SN=FP2-ABC123');

        $response->assertOk();
    }

    public function test_a_device_registered_in_bridge_mode_cannot_authenticate_as_adms_direct(): void
    {
        BiometricDevice::create([
            'serial_number'   => 'SHOULD-NOT-MATCH',
            'connection_mode' => 'bridge',
            'device_key'      => 'guardhouse-gt200',
            'label'           => 'Main Gate Guardhouse',
            'is_active'       => true,
        ]);

        $response = $this->get('/iclock/cdata?SN=SHOULD-NOT-MATCH&options=all');

        $response->assertForbidden();
    }
}

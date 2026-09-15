<?php

namespace App\Console\Commands;

use App\Models\BiometricDevice;
use Illuminate\Console\Command;

class RegisterAdmsDevice extends Command
{
    protected $signature = 'biometric:register-adms-device
        {serial_number : Hardware serial number printed on the device / shown in its network settings}
        {label : Human-readable name shown on the live feed, e.g. "Main Entrance FacePro2"}';

    protected $description = 'Register (or update) a biometric terminal that pushes ADMS directly to the server over the internet (no Atlas Sentinel relay).';

    public function handle(): int
    {
        $serialNumber = $this->argument('serial_number');

        $device = BiometricDevice::updateOrCreate(
            ['serial_number' => $serialNumber],
            [
                'device_key'      => $serialNumber,
                'connection_mode' => 'adms_direct',
                'label'           => $this->argument('label'),
                'is_active'       => true,
            ]
        );

        $this->info("Registered direct-ADMS device #{$device->id} ({$device->label}), SN {$serialNumber}.");

        return self::SUCCESS;
    }
}

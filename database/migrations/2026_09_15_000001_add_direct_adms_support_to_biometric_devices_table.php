<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('biometric_devices', function (Blueprint $table) {
            $table->string('serial_number')->nullable()->unique()->after('device_key')
                ->comment('Hardware serial number, for devices that push ADMS directly over the internet');
            $table->string('connection_mode')->default('bridge')->after('serial_number')
                ->comment("bridge = relayed via Atlas Sentinel; adms_direct = device pushes straight to the server");
        });

        // Relax to nullable — a direct-ADMS device has no Atlas Sentinel
        // equipment record. Uses ->change() (doctrine/dbal, already a
        // project dependency) so this works identically on both MySQL
        // (production) and SQLite (tests).
        Schema::table('biometric_devices', function (Blueprint $table) {
            $table->unsignedBigInteger('ict_equipment_device_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('biometric_devices', function (Blueprint $table) {
            $table->unsignedBigInteger('ict_equipment_device_id')->nullable(false)->change();
        });

        Schema::table('biometric_devices', function (Blueprint $table) {
            $table->dropColumn(['serial_number', 'connection_mode']);
        });
    }
};

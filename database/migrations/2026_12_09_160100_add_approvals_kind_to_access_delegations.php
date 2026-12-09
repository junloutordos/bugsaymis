<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('access_delegations', function (Blueprint $table) {
            $table->string('kind', 20)->default('module')->after('modules')->comment('module | approvals');
            $table->unsignedBigInteger('request_id')->nullable()->after('kind');
            $table->string('so_number', 100)->nullable()->after('request_id');
            $table->boolean('pause_delegator')->default(false)->after('so_number');
        });
    }

    public function down(): void
    {
        Schema::table('access_delegations', function (Blueprint $table) {
            $table->dropColumn(['kind', 'request_id', 'so_number', 'pause_delegator']);
        });
    }
};

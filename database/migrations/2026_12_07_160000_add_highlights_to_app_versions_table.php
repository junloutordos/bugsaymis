<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('app_versions', 'highlights')) {
            return;
        }

        Schema::table('app_versions', function (Blueprint $table) {
            $table->json('highlights')->nullable()->after('changes');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('app_versions', 'highlights')) {
            Schema::table('app_versions', function (Blueprint $table) {
                $table->dropColumn('highlights');
            });
        }
    }
};

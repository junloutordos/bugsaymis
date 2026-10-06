<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('class_records', 'allow_cross_grade')) {
            return;
        }

        Schema::table('class_records', function (Blueprint $table) {
            $table->boolean('allow_cross_grade')->default(false)->after('category_label');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('class_records', 'allow_cross_grade')) {
            Schema::table('class_records', function (Blueprint $table) {
                $table->dropColumn('allow_cross_grade');
            });
        }
    }
};

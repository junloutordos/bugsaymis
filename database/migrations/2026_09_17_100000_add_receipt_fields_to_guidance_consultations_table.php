<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasTable('guidance_consultations')) {
            Schema::table('guidance_consultations', function (Blueprint $table) {
                if (! Schema::hasColumn('guidance_consultations', 'reference_no')) {
                    $table->string('reference_no')->nullable()->unique()->after('brief_description');
                }

                if (! Schema::hasColumn('guidance_consultations', 'received_at')) {
                    $table->timestamp('received_at')->nullable()->after('reference_no');
                }

                if (! Schema::hasColumn('guidance_consultations', 'received_by')) {
                    $table->unsignedBigInteger('received_by')->nullable()->after('received_at');
                }
            });
        }
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        if (Schema::hasTable('guidance_consultations')) {
            Schema::table('guidance_consultations', function (Blueprint $table) {
                if (Schema::hasColumn('guidance_consultations', 'received_by')) {
                    $table->dropColumn('received_by');
                }

                if (Schema::hasColumn('guidance_consultations', 'received_at')) {
                    $table->dropColumn('received_at');
                }

                if (Schema::hasColumn('guidance_consultations', 'reference_no')) {
                    $table->dropColumn('reference_no');
                }
            });
        }
    }
};

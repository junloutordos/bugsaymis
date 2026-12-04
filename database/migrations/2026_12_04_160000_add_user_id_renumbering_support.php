<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The id a signature was sealed with, when the account has since been renumbered.
        Schema::table('digital_signatures', function (Blueprint $table) {
            $table->unsignedBigInteger('signed_as_id')->nullable()->after('signer_id');
        });

        Schema::create('user_id_renumberings', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('old_id')->unique();
            $table->unsignedBigInteger('new_id');
            $table->string('name');
            $table->timestamp('applied_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_id_renumberings');
        Schema::table('digital_signatures', fn (Blueprint $table) => $table->dropColumn('signed_as_id'));
    }
};

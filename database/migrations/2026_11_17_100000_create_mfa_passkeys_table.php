<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mfa_passkeys', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // base64url of the credential id. Browsers allow up to 1023 raw bytes (~1366 chars) but real ones are 16-255.
            $table->string('credential_id', 700)->unique();
            // JSON of the library's CredentialRecord (public key, counter, flags). Never exposed to the browser.
            $table->longText('source');
            $table->unsignedBigInteger('sign_count')->default(0);
            $table->string('name', 100);
            $table->string('aaguid', 36)->nullable();
            $table->json('transports')->nullable();
            $table->boolean('backup_eligible')->default(false);
            $table->boolean('backed_up')->default(false);
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();

            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mfa_passkeys');
    }
};

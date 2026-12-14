<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rc_payment_orders', function (Blueprint $t) {
            $t->id();
            $t->string('number', 30)->unique();
            $t->foreignId('request_id')->unique()->constrained('rc_requests')->cascadeOnDelete();
            $t->decimal('amount', 10, 2);
            $t->json('lines');
            $t->foreignId('issued_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });

        Schema::create('rc_windows', function (Blueprint $t) {
            $t->id();
            $t->string('name', 60);
            $t->string('prefix', 3);
            $t->string('role_name', 60);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        Schema::create('rc_tickets', function (Blueprint $t) {
            $t->id();
            $t->foreignId('window_id')->constrained('rc_windows')->cascadeOnDelete();
            $t->date('day');
            $t->string('prefix', 3);
            $t->unsignedInteger('seq');
            $t->boolean('priority')->default(false);
            $t->string('status', 10)->default('waiting');
            $t->foreignId('request_id')->nullable()->constrained('rc_requests')->nullOnDelete();
            $t->timestamp('called_at')->nullable();
            $t->timestamp('done_at')->nullable();
            $t->foreignId('served_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->unique(['day', 'prefix', 'seq']);
            $t->index(['day', 'window_id', 'status']);
        });

        foreach ([['Window 1', 'R', 'Registrar'], ['Cashier', 'C', 'Cashier']] as [$name, $prefix, $role]) {
            DB::table('rc_windows')->insert(['name' => $name, 'prefix' => $prefix, 'role_name' => $role, 'created_at' => now(), 'updated_at' => now()]);
        }
        DB::table('rc_settings')->insertOrIgnore(['key' => 'display_key', 'value' => Str::random(32), 'created_at' => now(), 'updated_at' => now()]);
    }

    public function down(): void
    {
        foreach (['rc_tickets', 'rc_windows', 'rc_payment_orders'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};

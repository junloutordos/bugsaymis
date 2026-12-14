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

        // A line holds the walk-in tickets; any of its windows calls the next one.
        Schema::create('rc_lines', function (Blueprint $t) {
            $t->id();
            $t->string('name', 60);
            $t->string('prefix', 3)->unique();
            $t->string('description', 120)->nullable();
            $t->boolean('is_open')->default(true);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        Schema::create('rc_windows', function (Blueprint $t) {
            $t->id();
            $t->foreignId('line_id')->constrained('rc_lines')->cascadeOnDelete();
            $t->string('name', 60);
            $t->string('role_name', 60);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        Schema::create('rc_tickets', function (Blueprint $t) {
            $t->id();
            $t->foreignId('line_id')->constrained('rc_lines')->cascadeOnDelete();
            $t->foreignId('window_id')->nullable()->constrained('rc_windows')->nullOnDelete(); // set when called
            $t->string('token', 64)->unique();
            $t->string('source', 10)->default('counter'); // counter | phone
            $t->date('day');
            $t->string('prefix', 3);
            $t->unsignedInteger('seq');
            $t->boolean('priority')->default(false);
            $t->boolean('priority_requested')->default(false); // asked from a phone, not yet confirmed by staff
            $t->string('status', 10)->default('waiting');
            $t->foreignId('request_id')->nullable()->constrained('rc_requests')->nullOnDelete();
            $t->timestamp('called_at')->nullable();
            $t->timestamp('acknowledged_at')->nullable(); // "I am on my way"
            $t->timestamp('done_at')->nullable();
            $t->text('push_subscription')->nullable();
            $t->boolean('notified_near')->default(false);
            $t->foreignId('served_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->unique(['day', 'prefix', 'seq']);
            $t->index(['day', 'line_id', 'status']);
            $t->index(['day', 'window_id', 'status']);
        });

        Schema::table('rc_items', function (Blueprint $t) {
            $t->unsignedSmallInteger('paused_days')->default(0)->after('paused_at'); // working days left out of the time used
            $t->timestamp('ready_at')->nullable()->after('paused_days');
        });

        $reports = DB::table('permissions')->where('name', 'request-center.reports')->value('id')
            ?? DB::table('permissions')->insertGetId(['name' => 'request-center.reports', 'module' => 'request-center', 'description' => 'See the ARTA dashboard', 'created_at' => now(), 'updated_at' => now()]);
        foreach (DB::table('roles')->whereIn('name', ['Registrar', 'OCD'])->pluck('id') as $role) {
            DB::table('permission_role')->insertOrIgnore(['permission_id' => $reports, 'role_id' => $role]);
        }

        DB::table('rc_sequences')->insertOrIgnore(['series' => 'O', 'next_seq' => 1, 'created_at' => now(), 'updated_at' => now()]);

        foreach ([['Registrar', 'R', 'Records and certificates', 'Window 1', 'Registrar'], ['Cashier', 'C', 'Payments', 'Cashier window', 'Cashier']] as [$line, $prefix, $about, $window, $role]) {
            $id = DB::table('rc_lines')->insertGetId(['name' => $line, 'prefix' => $prefix, 'description' => $about, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('rc_windows')->insert(['line_id' => $id, 'name' => $window, 'role_name' => $role, 'created_at' => now(), 'updated_at' => now()]);
        }
        DB::table('rc_settings')->insertOrIgnore(['key' => 'display_key', 'value' => Str::random(32), 'created_at' => now(), 'updated_at' => now()]);
    }

    public function down(): void
    {
        Schema::table('rc_items', fn (Blueprint $t) => $t->dropColumn(['paused_days', 'ready_at']));
        foreach (['rc_tickets', 'rc_windows', 'rc_lines', 'rc_payment_orders'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};

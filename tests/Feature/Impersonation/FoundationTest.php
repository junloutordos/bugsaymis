<?php

namespace Tests\Feature\Impersonation;

use App\Models\AuditLog;
use App\Models\Role;
use App\Models\StudentAuditLog;
use Database\Seeders\ImpersonationPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class FoundationTest extends TestCase
{
    use RefreshDatabase;

    public function test_audit_tables_have_nullable_impersonator_id(): void
    {
        $this->assertTrue(Schema::hasColumn('audit_logs', 'impersonator_id'));
        $this->assertTrue(Schema::hasColumn('student_audit_logs', 'impersonator_id'));
    }

    public function test_audit_models_persist_impersonator_id(): void
    {
        $log = AuditLog::create(['action' => 'x', 'impersonator_id' => 7]);
        $this->assertSame(7, (int) $log->fresh()->impersonator_id);

        $s = StudentAuditLog::create([
            'actor_type' => 'student', 'channel' => 'portal', 'category' => 'write',
            'action' => 'x', 'impersonator_id' => 7,
        ]);
        $this->assertSame(7, (int) $s->fresh()->impersonator_id);
    }

    public function test_seeder_grants_permission_to_administrator_only(): void
    {
        $admin = Role::firstOrCreate(['name' => 'Administrator']);
        $staff = Role::firstOrCreate(['name' => 'Staff']);

        $this->seed(ImpersonationPermissionSeeder::class);

        $this->assertTrue($admin->permissions()->where('name', 'impersonation.start')->exists());
        $this->assertFalse($staff->permissions()->where('name', 'impersonation.start')->exists());
    }

    public function test_config_defaults(): void
    {
        $this->assertSame(60, config('impersonation.max_minutes'));
        $this->assertSame('impersonation-sandbox/', config('impersonation.sandbox_prefix'));
        $this->assertFalse(config('impersonation.allow_real_commit'));
    }
}

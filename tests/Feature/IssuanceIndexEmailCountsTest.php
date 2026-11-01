<?php

namespace Tests\Feature;

use App\Models\Issuance;
use App\Models\IssuanceRecipient;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class IssuanceIndexEmailCountsTest extends TestCase
{
    use RefreshDatabase;

    public function test_index_reports_email_counts_per_issuance_for_admin(): void
    {
        $permission = Permission::firstOrCreate(
            ['name' => 'issuances.manage'],
            ['module' => 'Issuances', 'description' => 'issuances.manage'],
        );
        $role = Role::create(['name' => 'IssuanceAdminTester_' . uniqid()]);
        $role->permissions()->attach($permission->id);
        $admin = User::factory()->create();
        $admin->roles()->attach($role->id);

        $issuance = Issuance::create([
            'type' => 'MEMO', 'control_number' => 'MEMO-2026-11-' . uniqid(), 'series_no' => 1,
            'year' => 2026, 'month' => 11, 'title' => 'Counts', 'recipient_type' => 'individual_staff',
            'status' => 'released', 'released_at' => now(), 'created_by' => $admin->id,
        ]);

        foreach (['sent', 'sent', 'failed', 'pending', 'skipped'] as $status) {
            IssuanceRecipient::create([
                'issuance_id' => $issuance->id,
                'user_id' => User::factory()->create()->id,
                'email_status' => $status,
            ]);
        }

        $this->actingAs($admin)->get(route('issuances.index'))
            ->assertInertia(fn ($page) => $page
                ->where('issuances.0.email_counts', ['sent' => 2, 'failed' => 1, 'pending' => 1, 'skipped' => 1]));
    }
}

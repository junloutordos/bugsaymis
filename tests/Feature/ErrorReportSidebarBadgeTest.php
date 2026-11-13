<?php

namespace Tests\Feature;

use App\Models\ErrorReport;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/** Sidebar badge on "Error Reports": open, non-duplicate reports, managers only. */
class ErrorReportSidebarBadgeTest extends TestCase
{
    use RefreshDatabase;

    private function report(string $status, ?int $duplicateOf = null): ErrorReport
    {
        return ErrorReport::create([
            'report_no' => 'ERR-2026-'.str_pad((string) (ErrorReport::count() + 1), 4, '0', STR_PAD_LEFT),
            'user_id' => User::factory()->create()->id, 'title' => 'Something broke',
            'description' => 'It did not work when I pressed the button.', 'status' => $status, 'priority' => 'medium',
            'kind' => 'bug', 'evidence_level' => 'client_captured', 'duplicate_of_id' => $duplicateOf,
        ]);
    }

    private function manager(): User
    {
        $user = User::factory()->create();
        $role = Role::create(['name' => 'ER Manager '.uniqid()]);
        $role->permissions()->attach(Permission::firstOrCreate(['name' => 'error-reports.manage'], ['module' => 'Support', 'description' => 'x']));
        $user->roles()->attach($role);

        return $user;
    }

    private function badge(User $user): int
    {
        Cache::flush();
        $count = null;

        $this->actingAs($user)->get(route('error-reports.my'))
            ->assertOk()
            ->assertInertia(function ($page) use (&$count) {
                $count = (int) $page->toArray()['props']['errorReportQueueCount'];
            });

        return $count;
    }

    public function test_manager_badge_counts_only_open_reports_that_are_not_duplicates(): void
    {
        $original = $this->report('open');
        $this->report('open');
        $this->report('in_progress');
        $this->report('resolved');
        $this->report('open', $original->id);

        $this->assertSame(2, $this->badge($this->manager()));
    }

    public function test_non_manager_never_sees_a_count(): void
    {
        $this->report('open');

        $this->assertSame(0, $this->badge(User::factory()->create()));
    }
}
